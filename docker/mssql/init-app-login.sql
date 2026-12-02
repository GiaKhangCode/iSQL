-- Tạo database sandbox và login của ứng dụng (không thuộc sysadmin). Chạy lại nhiều lần được.
-- Chạy bằng sa, truyền mật khẩu qua biến sqlcmd APP_PASSWORD (không chứa dấu nháy đơn).
SET NOCOUNT ON;
GO

IF DB_ID(N'sql_practice') IS NULL
    CREATE DATABASE [sql_practice];
GO

IF SUSER_ID(N'isql_app') IS NULL
    CREATE LOGIN [isql_app] WITH PASSWORD = N'$(APP_PASSWORD)', DEFAULT_DATABASE = [sql_practice];
ELSE
    ALTER LOGIN [isql_app] WITH PASSWORD = N'$(APP_PASSWORD)', DEFAULT_DATABASE = [sql_practice];
GO

-- Không cho liệt kê các database khác trên máy chủ.
DENY VIEW ANY DATABASE TO [isql_app];
GO

-- Login của tiến trình canh (watchdog.sql): chỉ xem và hủy phiên.
IF SUSER_ID(N'isql_watchdog') IS NULL
    CREATE LOGIN [isql_watchdog] WITH PASSWORD = N'$(WATCHDOG_PASSWORD)';
ELSE
    ALTER LOGIN [isql_watchdog] WITH PASSWORD = N'$(WATCHDOG_PASSWORD)';
GRANT VIEW SERVER STATE, ALTER ANY CONNECTION TO [isql_watchdog];
GO

-- msdb mở cho mọi login qua user guest; tạo user riêng và cấm kết nối để chặn.
USE [msdb];
GO

IF USER_ID(N'isql_app') IS NULL
    CREATE USER [isql_app] FOR LOGIN [isql_app];
GO

DENY CONNECT TO [isql_app];
GO

USE [master];
GO

-- Trần dung lượng để một script ghi liên tục không làm đầy ổ đĩa máy chủ. Sandbox không cần khôi phục theo thời
-- điểm, nên dùng SIMPLE để log được tái sử dụng (FULL mà không sao lưu log thì log chỉ tăng đến khi chạm trần).
ALTER DATABASE [sql_practice] SET RECOVERY SIMPLE;
DECLARE @cap NVARCHAR(MAX) = N'';
SELECT @cap += N'ALTER DATABASE ' + QUOTENAME(DB_NAME(database_id)) + N' MODIFY FILE (NAME = ' + QUOTENAME(name)
    + N', MAXSIZE = ' + CAST(target_mb AS NVARCHAR(10)) + N'MB);'
FROM (
    SELECT database_id, name, size, max_size,
           CASE WHEN database_id = DB_ID(N'tempdb') THEN 1024 WHEN type_desc = 'LOG' THEN 2048 ELSE 4096 END AS target_mb
    FROM sys.master_files WHERE database_id IN (DB_ID(N'tempdb'), DB_ID(N'sql_practice'))
) f
-- Bỏ qua file đã lớn hơn trần hoặc đã đặt đúng trần.
WHERE size / 128 < target_mb AND max_size <> target_mb * 128;
EXEC (@cap);
GO

USE [sql_practice];
GO

IF USER_ID(N'isql_app') IS NULL
    CREATE USER [isql_app] FOR LOGIN [isql_app] WITH DEFAULT_SCHEMA = [dbo];
ELSE
    ALTER USER [isql_app] WITH LOGIN = [isql_app], DEFAULT_SCHEMA = [dbo];
GO

-- Quyền của ứng dụng, chỉ trong database này: đọc và dọn các schema sandbox. Không cấp db_owner.
-- Mã của người dùng KHÔNG chạy bằng login này mà bằng user riêng của từng schema (phần dưới).
GRANT CREATE SCHEMA, CREATE TABLE, CREATE VIEW, CREATE PROCEDURE, CREATE FUNCTION,
      CREATE TYPE, CREATE SYNONYM TO [isql_app];
GRANT ALTER ANY SCHEMA, SELECT, INSERT, UPDATE, DELETE, EXECUTE, REFERENCES, VIEW DEFINITION TO [isql_app];
GO

-- ───────────── Cô lập sandbox: mỗi schema có user chủ (<schema>_o) và user chạy mã (<schema>_r) ─────────────

-- Quyền tạo đối tượng của user chạy mã; việc tạo ở schema nào còn cần ALTER trên schema đó.
IF DATABASE_PRINCIPAL_ID(N'sandbox_runner') IS NULL
    CREATE ROLE [sandbox_runner];
GRANT CREATE TABLE, CREATE VIEW, CREATE PROCEDURE, CREATE FUNCTION, CREATE TYPE, CREATE SYNONYM,
      CREATE RULE, CREATE DEFAULT TO [sandbox_runner];

-- Thành viên được mạo danh các user chạy mã.
IF DATABASE_PRINCIPAL_ID(N'sandbox_manager') IS NULL
    CREATE ROLE [sandbox_manager];
ALTER ROLE [sandbox_manager] ADD MEMBER [isql_app];
GO

-- Tạo lại thủ tục và chứng chỉ ký mỗi lần chạy script.
IF OBJECT_ID(N'dbo.sandbox_create') IS NOT NULL DROP PROCEDURE dbo.sandbox_create;
IF OBJECT_ID(N'dbo.sandbox_drop') IS NOT NULL DROP PROCEDURE dbo.sandbox_drop;
IF OBJECT_ID(N'dbo.sandbox_unversion') IS NOT NULL DROP PROCEDURE dbo.sandbox_unversion;
IF DATABASE_PRINCIPAL_ID(N'sandbox_cert_user') IS NOT NULL DROP USER [sandbox_cert_user];
IF EXISTS (SELECT 1 FROM sys.certificates WHERE name = N'sandbox_cert') DROP CERTIFICATE [sandbox_cert];
GO

SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
GO

-- Tạo schema sandbox cùng hai user, hoặc chuyển schema cũ (do dbo sở hữu) sang mô hình này. Chạy lại không đổi gì.
CREATE PROCEDURE dbo.sandbox_create @name SYSNAME AS
BEGIN
    SET NOCOUNT ON;
    -- Khi deadlock với bài đang chạy, lượt tạo sandbox là bên bị hủy (ứng dụng tự thử lại).
    SET DEADLOCK_PRIORITY LOW;
    IF @name IS NULL OR LEN(@name) > 100 OR @name LIKE N'%[^a-zA-Z0-9_]%'
        OR (@name NOT LIKE N'sv[_]%' AND @name NOT LIKE N'exp[_]%')
        THROW 50001, 'Invalid sandbox name.', 1;

    DECLARE @owner SYSNAME = @name + N'_o', @runner SYSNAME = @name + N'_r';

    -- Quyền mạo danh được cấp sau cùng, nên có nó nghĩa là mọi bước trước đã xong.
    IF EXISTS (SELECT 1 FROM sys.schemas WHERE name = @name AND principal_id = USER_ID(@owner))
        AND EXISTS (SELECT 1 FROM sys.database_permissions
                    WHERE class = 4 AND type = 'IM' AND major_id = USER_ID(@runner))
        RETURN;

    DECLARE @s NVARCHAR(300) = QUOTENAME(@name), @o NVARCHAR(300) = QUOTENAME(@owner),
            @r NVARCHAR(300) = QUOTENAME(@runner), @sql NVARCHAR(MAX), @lock INT;

    -- Một khóa chung cho mọi lần tạo/xóa: sửa user, role, quyền đồng thời gây deadlock trên bảng hệ thống.
    -- Không gói trong giao dịch: mỗi lệnh nhả khóa metadata ngay, bài đang chạy không bị chặn lâu.
    EXEC @lock = sp_getapplock @Resource = N'sandbox_provisioning', @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 30000;
    IF @lock < 0 THROW 50002, 'Sandbox lock time out.', 1;

    BEGIN TRY
        IF USER_ID(@owner) IS NULL
        BEGIN
            SET @sql = N'CREATE USER ' + @o + N' WITHOUT LOGIN';
            EXEC (@sql);
        END
        IF USER_ID(@runner) IS NULL
        BEGIN
            SET @sql = N'CREATE USER ' + @r + N' WITHOUT LOGIN WITH DEFAULT_SCHEMA = ' + @s;
            EXEC (@sql);
        END
        IF SCHEMA_ID(@name) IS NULL
        BEGIN
            SET @sql = N'CREATE SCHEMA ' + @s + N' AUTHORIZATION ' + @o;
            EXEC (@sql);
        END
        ELSE IF NOT EXISTS (SELECT 1 FROM sys.schemas WHERE name = @name AND principal_id = USER_ID(@owner))
        BEGIN
            SET @sql = N'ALTER AUTHORIZATION ON SCHEMA::' + @s + N' TO ' + @o;
            EXEC (@sql);
        END

        -- Không cấp CONTROL: user chạy mã không tự cấp được quyền cho người khác.
        SET @sql = N'GRANT ALTER, SELECT, INSERT, UPDATE, DELETE, EXECUTE, REFERENCES, VIEW DEFINITION ON SCHEMA::' + @s + N' TO ' + @r;
        EXEC (@sql);
        SET @sql = N'ALTER ROLE [sandbox_runner] ADD MEMBER ' + @r;
        EXEC (@sql);
        SET @sql = N'GRANT IMPERSONATE ON USER::' + @r + N' TO [sandbox_manager]';
        EXEC (@sql);

        EXEC sp_releaseapplock @Resource = N'sandbox_provisioning', @LockOwner = 'Session';
    END TRY
    BEGIN CATCH
        EXEC sp_releaseapplock @Resource = N'sandbox_provisioning', @LockOwner = 'Session';
        THROW;
    END CATCH
END
GO

-- Xóa schema sandbox đã dọn sạch đối tượng, cùng hai user của nó.
CREATE PROCEDURE dbo.sandbox_drop @name SYSNAME AS
BEGIN
    SET NOCOUNT ON;
    SET DEADLOCK_PRIORITY LOW;
    IF @name IS NULL OR LEN(@name) > 100 OR @name LIKE N'%[^a-zA-Z0-9_]%'
        OR (@name NOT LIKE N'sv[_]%' AND @name NOT LIKE N'exp[_]%' AND @name NOT LIKE N'stu[_]%')
        THROW 50001, 'Invalid sandbox name.', 1;

    DECLARE @owner SYSNAME = @name + N'_o', @runner SYSNAME = @name + N'_r';
    DECLARE @s NVARCHAR(300) = QUOTENAME(@name), @o NVARCHAR(300) = QUOTENAME(@owner),
            @r NVARCHAR(300) = QUOTENAME(@runner), @sql NVARCHAR(MAX), @lock INT;

    EXEC @lock = sp_getapplock @Resource = N'sandbox_provisioning', @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 30000;
    IF @lock < 0 THROW 50002, 'Sandbox lock time out.', 1;

    BEGIN TRY
        -- Thu hồi quyền mạo danh trước: lượt tạo chạy song song sẽ thấy sandbox chưa hoàn chỉnh. Quyền này ghi
        -- người cấp là chính user đó nên cũng phải thu hồi mới xóa được user.
        IF USER_ID(@runner) IS NOT NULL
        BEGIN
            SET @sql = N'REVOKE IMPERSONATE ON USER::' + @r + N' FROM [sandbox_manager] AS ' + @r;
            EXEC (@sql);
        END
        IF SCHEMA_ID(@name) IS NOT NULL
        BEGIN
            SET @sql = N'DROP SCHEMA ' + @s;
            EXEC (@sql);
        END
        IF USER_ID(@runner) IS NOT NULL
        BEGIN
            SET @sql = N'DROP USER ' + @r;
            EXEC (@sql);
        END
        IF USER_ID(@owner) IS NOT NULL
        BEGIN
            SET @sql = N'DROP USER ' + @o;
            EXEC (@sql);
        END

        EXEC sp_releaseapplock @Resource = N'sandbox_provisioning', @LockOwner = 'Session';
    END TRY
    BEGIN CATCH
        EXEC sp_releaseapplock @Resource = N'sandbox_provisioning', @LockOwner = 'Session';
        THROW;
    END CATCH
END
GO

-- Tắt versioning của bảng temporal trong schema sandbox (cần CONTROL) để ứng dụng xóa được bảng.
CREATE PROCEDURE dbo.sandbox_unversion @name SYSNAME AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @name IS NULL OR LEN(@name) > 100 OR @name LIKE N'%[^a-zA-Z0-9_]%'
        OR (@name NOT LIKE N'sv[_]%' AND @name NOT LIKE N'exp[_]%' AND @name NOT LIKE N'stu[_]%')
        THROW 50001, 'Invalid sandbox name.', 1;

    DECLARE @sql NVARCHAR(MAX) = N'';
    SELECT @sql += N'ALTER TABLE ' + QUOTENAME(@name) + N'.' + QUOTENAME(name) + N' SET (SYSTEM_VERSIONING = OFF);'
    FROM sys.tables WHERE schema_id = SCHEMA_ID(@name) AND temporal_type = 2;
    EXEC (@sql);
END
GO

-- Quyền cao chỉ có hiệu lực bên trong các thủ tục đã ký: user của chứng chỉ không đăng nhập hay mạo danh được,
-- khóa riêng bị xóa sau khi ký, và sửa thủ tục thì chữ ký mất.
DECLARE @password NVARCHAR(80) = CONVERT(NVARCHAR(64), CRYPT_GEN_RANDOM(24), 2) + N'aA1!';
DECLARE @sql NVARCHAR(MAX) =
      N'CREATE CERTIFICATE sandbox_cert ENCRYPTION BY PASSWORD = ''' + @password + N''' WITH SUBJECT = ''sandbox provisioning'';'
    + N'ADD SIGNATURE TO dbo.sandbox_create BY CERTIFICATE sandbox_cert WITH PASSWORD = ''' + @password + N''';'
    + N'ADD SIGNATURE TO dbo.sandbox_drop BY CERTIFICATE sandbox_cert WITH PASSWORD = ''' + @password + N''';'
    + N'ADD SIGNATURE TO dbo.sandbox_unversion BY CERTIFICATE sandbox_cert WITH PASSWORD = ''' + @password + N''';'
    + N'ALTER CERTIFICATE sandbox_cert REMOVE PRIVATE KEY;';
EXEC (@sql);
GO

CREATE USER [sandbox_cert_user] FROM CERTIFICATE [sandbox_cert];
GRANT CONTROL TO [sandbox_cert_user];
GRANT EXECUTE ON dbo.sandbox_create TO [isql_app];
GRANT EXECUTE ON dbo.sandbox_drop TO [isql_app];
GRANT EXECUTE ON dbo.sandbox_unversion TO [isql_app];
GO
