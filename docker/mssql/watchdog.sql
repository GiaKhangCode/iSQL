-- Hủy phiên chạy SQL của người dùng sống quá lâu. Thời gian chờ phía ứng dụng không ngắt được batch trả phản hồi
-- liên tục (ví dụ WHILE 1 = 1 DECLARE @x INT = 1), nên cần một bên ngoài. Chạy bằng login isql_watchdog.
-- Biến sqlcmd MAX_SECONDS: tuổi tối đa của một phiên, phải lớn hơn SQLSRV_RUN_TIMEOUT.
SET NOCOUNT ON;
WHILE 1 = 1
BEGIN
    BEGIN TRY
        DECLARE @sql NVARCHAR(MAX);
        SET @sql = N'';
        SELECT @sql += N'KILL ' + CAST(session_id AS NVARCHAR(10)) + N';'
        FROM sys.dm_exec_sessions
        WHERE is_user_process = 1 AND program_name = N'isql_sandbox'
          AND login_time < DATEADD(SECOND, -$(MAX_SECONDS), GETDATE());

        IF @sql <> N''
        BEGIN
            RAISERROR (N'Huy phien sandbox qua han: %s', 0, 1, @sql) WITH NOWAIT;
            EXEC (@sql);
        END
    END TRY
    BEGIN CATCH
        -- Phiên vừa tự kết thúc: bỏ qua, lượt sau kiểm tra lại.
        PRINT ERROR_MESSAGE();
    END CATCH
    WAITFOR DELAY '00:00:05';
END
