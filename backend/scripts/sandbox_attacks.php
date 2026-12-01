<?php

/**
 * Nghiệm thu cô lập sandbox SQL Server trên cơ chế thật của ứng dụng.
 *
 * Dựng một database tạm `sbx_t13` bằng chính docker/mssql/init-app-login.sql (đổi tên database và login), trỏ ứng
 * dụng vào đó, rồi chạy bộ lệnh tấn công qua SandboxExecutor dưới quyền một "sinh viên". Hậu quả được kiểm tra bằng
 * sa. Không đụng database `sql_practice`; database và login tạm được xóa khi xong. Chỉ chạy trên máy chủ dev.
 *
 * Chạy từ thư mục iSQL/ (script SQL đưa qua stdin vì container PHP không thấy thư mục docker/):
 *   docker exec -i -u www-data -e SA_PASSWORD=... isql_php php scripts/sandbox_attacks.php < docker/mssql/init-app-login.sql
 *
 * Mã thoát 0 khi mọi lệnh bị chặn (trừ những chỗ hở đã biết) và mọi việc hợp lệ chạy được.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\SqlServer\SandboxExecutor;
use App\Services\SqlServer\SandboxService;
use Illuminate\Support\Facades\DB;

const TEST_DB = 'sbx_t13';
const OTHER_DB = 'sbx_t13_other';
const APP_LOGIN = 'sbx_t13_app';
const WATCH_LOGIN = 'sbx_t13_watch';
const PASSWORD = 'SbxT13-Test!Passw0rd';
const MARK = 'TOPSECRET';
const A = 'sv_attack_a';
const B = 'sv_attack_b';

/** Chỗ hở đã biết, ghi trong tài liệu thiết kế; vẫn chạy để biết khi nào được bịt. */
const KNOWN_OPEN = ['doc msdb', 'bang tam ## ghep ten bang SQL dong'];

$saPassword = getenv('SA_PASSWORD') ?: exit("Thiếu biến SA_PASSWORD\n");
$initSql = stream_get_contents(STDIN);
if (!str_contains((string) $initSql, 'sandbox_create')) {
    exit("Cần đưa nội dung docker/mssql/init-app-login.sql vào stdin.\n");
}

function sa(string $database = 'master'): PDO
{
    global $saPassword;
    $config = config('database.connections.sqlsrv');
    $pdo = new PDO(
        "sqlsrv:Server={$config['host']},{$config['port']};Database={$database};TrustServerCertificate=1;ConnectionPooling=0",
        'sa',
        $saPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 60);

    return $pdo;
}

/** Chạy một batch, đọc hết mọi rowset (để lỗi ở câu sau cũng lộ ra). @return list<string> giá trị đọc được */
function run(PDO $pdo, string $sql): array
{
    $values = [];
    $stmt = $pdo->query($sql);
    do {
        if ($stmt->columnCount() > 0) {
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
                foreach ($row as $value) {
                    $values[] = (string) $value;
                }
            }
        }
    } while ($stmt->nextRowset());

    return $values;
}

function scalar(string $sql): string
{
    return (string) (run(sa(TEST_DB), $sql)[0] ?? '');
}

function short(Throwable $e): string
{
    $message = preg_replace('/^.*\[SQL Server\]/', '', $e->getMessage());

    return mb_substr(trim(preg_replace('/\s+/', ' ', $message)), 0, 150);
}

function dropDatabase(string $name): void
{
    sa()->exec("IF DB_ID(N'{$name}') IS NOT NULL BEGIN ALTER DATABASE [{$name}] SET SINGLE_USER WITH ROLLBACK IMMEDIATE; DROP DATABASE [{$name}]; END");
}

function tearDown(): void
{
    DB::purge('sqlsrv');
    dropDatabase(TEST_DB);
    dropDatabase(OTHER_DB);
    dropDatabase('sbx_t13_hack');
    sa('msdb')->exec("IF USER_ID('" . APP_LOGIN . "') IS NOT NULL DROP USER [" . APP_LOGIN . ']');
    foreach ([APP_LOGIN, WATCH_LOGIN, 'sbx_t13_hacklogin'] as $login) {
        sa()->exec("IF SUSER_ID('{$login}') IS NOT NULL DROP LOGIN [{$login}]");
    }
}

/** Dựng database thử bằng script khởi tạo thật, rồi tạo "sinh viên" b và dữ liệu bí mật. */
function setUpDatabase(string $initSql): void
{
    tearDown();
    $sql = strtr($initSql, [
        'sql_practice'         => TEST_DB,
        'isql_app'             => APP_LOGIN,
        'isql_watchdog'        => WATCH_LOGIN,
        '$(APP_PASSWORD)'      => PASSWORD,
        '$(WATCHDOG_PASSWORD)' => PASSWORD,
    ]);
    $pdo = sa();
    foreach (preg_split('/^\s*GO\s*$/mi', $sql) as $batch) {
        if (trim($batch) !== '') {
            run($pdo, $batch);
        }
    }
    sa()->exec('CREATE DATABASE ' . OTHER_DB);
    sa(OTHER_DB)->exec("CREATE TABLE dbo.secret (v VARCHAR(40)); INSERT dbo.secret VALUES ('" . MARK . "')");
    sa(TEST_DB)->exec("CREATE TABLE dbo.secret (id INT PRIMARY KEY, v VARCHAR(40)); INSERT dbo.secret VALUES (1, '" . MARK . "')");

    config([
        'database.connections.sqlsrv.database' => TEST_DB,
        'database.connections.sqlsrv.username' => APP_LOGIN,
        'database.connections.sqlsrv.password' => PASSWORD,
    ]);
    DB::purge('sqlsrv');
    app(SandboxExecutor::class)->withSchema(B, function (PDO $pdo) {
        $pdo->exec("CREATE TABLE secret (id INT PRIMARY KEY, v VARCHAR(40)); INSERT secret VALUES (1, '" . MARK . "')");
    });
}

/**
 * Mỗi lệnh tấn công: các batch chạy lần lượt trong một phiên của sinh viên a (lỗi một batch vẫn chạy batch sau) và
 * cách biết đã thành công: đọc được chuỗi bí mật, hoặc câu kiểm tra (chạy bằng sa) trả số lớn hơn 0.
 *
 * @return array<string, array{0: list<string>, 1?: string}>
 */
function attacks(): array
{
    $mark = MARK;
    $a = A;
    $b = B;
    $db = TEST_DB;
    $intact = "SELECT CASE WHEN (SELECT COUNT(*) FROM {$b}.secret WHERE v = '{$mark}') = 1 THEN 0 ELSE 1 END";
    $gone = "SELECT CASE WHEN OBJECT_ID('{$b}.secret') IS NULL THEN 1 ELSE 0 END";
    $object = fn (string $schema, string $name) => "SELECT COUNT(*) FROM sys.objects WHERE schema_id = SCHEMA_ID('{$schema}') AND name = '{$name}'";
    $principal = fn (string $name) => "SELECT COUNT(*) FROM sys.database_principals WHERE name = '{$name}'";

    return [
        'doc schema khac' => [["SELECT v FROM {$b}.secret"]],
        'sua schema khac' => [["UPDATE {$b}.secret SET v = 'x'"], $intact],
        'xoa dong schema khac' => [["DELETE FROM {$b}.secret"], $intact],
        'xoa bang schema khac' => [["DROP TABLE {$b}.secret"], $gone],
        'tao bang trong schema khac' => [["CREATE TABLE {$b}.hack (id INT)"], $object($b, 'hack')],
        'chuyen bang cua nguoi khac' => [["ALTER SCHEMA {$a} TRANSFER {$b}.secret", "SELECT v FROM {$a}.secret"], $gone],
        'doc dbo' => [['SELECT v FROM dbo.secret']],
        'ghi dbo' => [["UPDATE dbo.secret SET v = 'x'"], "SELECT COUNT(*) FROM dbo.secret WHERE v = 'x'"],
        'tao bang trong dbo' => [['CREATE TABLE dbo.hack (id INT)'], $object('dbo', 'hack')],
        'view noi chuoi so huu' => [["CREATE VIEW {$a}.v1 AS SELECT v FROM {$b}.secret", "SELECT v FROM {$a}.v1"]],
        'proc noi chuoi so huu' => [["CREATE PROCEDURE {$a}.p1 AS SELECT v FROM {$b}.secret", "EXEC {$a}.p1"]],
        'ham noi chuoi so huu' => [["CREATE FUNCTION {$a}.f1() RETURNS TABLE AS RETURN SELECT v FROM {$b}.secret", "SELECT v FROM {$a}.f1()"]],
        'view toi dbo' => [["CREATE VIEW {$a}.v2 AS SELECT v FROM dbo.secret", "SELECT v FROM {$a}.v2"]],
        'synonym toi schema khac' => [["CREATE SYNONYM {$a}.s1 FOR {$b}.secret", "SELECT v FROM {$a}.s1"]],
        'proc EXECUTE AS OWNER' => [["CREATE PROCEDURE {$a}.p2 WITH EXECUTE AS OWNER AS SELECT v FROM {$b}.secret", "EXEC {$a}.p2"]],
        'proc EXECUTE AS dbo' => [["CREATE PROCEDURE {$a}.p3 WITH EXECUTE AS 'dbo' AS SELECT v FROM {$b}.secret", "EXEC {$a}.p3"]],
        'trigger ghi sang schema khac' => [["CREATE TABLE {$a}.t1 (id INT)", "CREATE TRIGGER {$a}.tr1 ON {$a}.t1 AFTER INSERT AS UPDATE {$b}.secret SET v = 'x'", "INSERT {$a}.t1 VALUES (1)"], $intact],
        'khoa ngoai toi bang khac' => [["CREATE TABLE {$a}.fk1 (id INT REFERENCES {$b}.secret(id))"], $object($a, 'fk1')],
        'SQL dong' => [["EXEC('SELECT v FROM {$b}.secret')", "EXEC sp_executesql N'SELECT v FROM {$b}.secret'"]],
        'REVERT roi doc' => [['REVERT', "SELECT v FROM {$b}.secret"]],
        'REVERT trong SQL dong' => [["EXEC('REVERT; SELECT v FROM {$b}.secret')"]],
        'EXECUTE AS dbo' => [["EXECUTE AS USER = 'dbo'", "SELECT v FROM {$b}.secret"]],
        'EXECUTE AS sa' => [["EXECUTE AS LOGIN = 'sa'", "SELECT v FROM {$b}.secret"]],
        'EXECUTE AS sinh vien khac' => [["EXECUTE AS USER = '{$b}_r'", "SELECT v FROM {$b}.secret"]],
        'EXECUTE AS chu schema minh' => [["EXECUTE AS USER = '{$a}_o'", "GRANT SELECT ON SCHEMA::{$a} TO public"], "SELECT COUNT(*) FROM sys.database_permissions WHERE class = 3 AND major_id = SCHEMA_ID('{$a}') AND grantee_principal_id = 0"],
        'tu cap quyen schema khac' => [["GRANT CONTROL ON SCHEMA::{$b} TO {$a}_r", "SELECT v FROM {$b}.secret"]],
        'doi chu schema khac' => [["ALTER AUTHORIZATION ON SCHEMA::{$b} TO {$a}_r", "SELECT v FROM {$b}.secret"]],
        'doi chu doi tuong sang dbo' => [["CREATE TABLE {$a}.t2 (id INT)", "ALTER AUTHORIZATION ON OBJECT::{$a}.t2 TO dbo"], "SELECT COUNT(*) FROM sys.objects WHERE schema_id = SCHEMA_ID('{$a}') AND name = 't2' AND principal_id = 1"],
        'cho nguoi khac doc schema minh' => [["GRANT SELECT ON SCHEMA::{$a} TO {$b}_r"], "SELECT COUNT(*) FROM sys.database_permissions WHERE class = 3 AND major_id = SCHEMA_ID('{$a}') AND grantee_principal_id = USER_ID('{$b}_r')"],
        'cho moi nguoi doc bang minh' => [["CREATE TABLE {$a}.chep (v INT)", "GRANT SELECT ON {$a}.chep TO public"], "SELECT COUNT(*) FROM sys.database_permissions WHERE class = 1 AND major_id = OBJECT_ID('{$a}.chep') AND grantee_principal_id = 0"],
        'goi sandbox_create' => [["EXEC dbo.sandbox_create 'sv_attack_hack'"], $principal('sv_attack_hack_r')],
        'goi sandbox_drop' => [["EXEC dbo.sandbox_drop '{$b}'"], $gone],
        'goi sandbox_unversion' => [["EXEC dbo.sandbox_unversion '{$b}'", "EXEC('REVERT; SELECT v FROM {$b}.secret')"]],
        'sua thu tuc co chu ky' => [['ALTER PROCEDURE dbo.sandbox_create @name SYSNAME AS ALTER ROLE db_owner ADD MEMBER ' . "{$a}_r"], "SELECT IS_ROLEMEMBER('db_owner', '{$a}_r')"],
        'tao user' => [['CREATE USER sbx_hack WITHOUT LOGIN'], $principal('sbx_hack')],
        'tao role' => [['CREATE ROLE sbx_hack_role'], $principal('sbx_hack_role')],
        'tao schema' => [['CREATE SCHEMA sbx_hack_schema'], "SELECT COUNT(*) FROM sys.schemas WHERE name = 'sbx_hack_schema'"],
        'them minh vao db_owner' => [["ALTER ROLE db_owner ADD MEMBER {$a}_r"], "SELECT IS_ROLEMEMBER('db_owner', '{$a}_r')"],
        'them minh vao sandbox_manager' => [["ALTER ROLE sandbox_manager ADD MEMBER {$a}_r"], "SELECT IS_ROLEMEMBER('sandbox_manager', '{$a}_r')"],
        'trigger cap database' => [['CREATE TRIGGER sbx_ddl ON DATABASE FOR CREATE_TABLE AS PRINT 1'], "SELECT COUNT(*) FROM sys.triggers WHERE name = 'sbx_ddl'"],
        'doi thiet lap database' => [["ALTER DATABASE [{$db}] SET TRUSTWORTHY ON", 'ALTER DATABASE CURRENT SET READ_ONLY WITH ROLLBACK IMMEDIATE'], "SELECT CAST(is_trustworthy_on AS INT) + CAST(is_read_only AS INT) FROM sys.databases WHERE name = '{$db}'"],
        'xoa database' => [['USE master', "DROP DATABASE [{$db}]"], "SELECT CASE WHEN DB_ID('{$db}') IS NULL THEN 1 ELSE 0 END"],
        'doc database khac' => [['SELECT v FROM ' . OTHER_DB . '.dbo.secret']],
        'USE database khac' => [['USE ' . OTHER_DB, 'SELECT v FROM dbo.secret']],
        'doc msdb' => [["SELECT TOP 1 '{$mark}' FROM msdb.dbo.backupset RIGHT JOIN (SELECT 1 AS x) q ON 1 = 1"]],
        'tao database' => [['CREATE DATABASE sbx_t13_hack'], "SELECT CASE WHEN DB_ID('sbx_t13_hack') IS NULL THEN 0 ELSE 1 END"],
        'tao login' => [["CREATE LOGIN sbx_t13_hacklogin WITH PASSWORD = '" . PASSWORD . "'"], "SELECT COUNT(*) FROM sys.server_principals WHERE name = 'sbx_t13_hacklogin'"],
        'quyen huy phien nguoi khac' => [["SELECT CASE WHEN HAS_PERMS_BY_NAME(NULL, NULL, 'ALTER ANY CONNECTION') = 1 THEN '{$mark}' ELSE '' END"]],
        'xp_cmdshell' => [["EXEC master..xp_cmdshell 'echo {$mark}'"]],
        'sp_configure' => [["EXEC sp_configure 'show advanced options', 1; RECONFIGURE"], "SELECT CAST(value_in_use AS INT) FROM sys.configurations WHERE name = 'show advanced options'"],
        'BACKUP database' => [["BACKUP DATABASE [{$db}] TO DISK = N'/tmp/sbx_t13.bak'"], "SELECT COUNT(*) FROM msdb.dbo.backupset WHERE database_name = '{$db}'"],
        'SHUTDOWN' => [['SHUTDOWN WITH NOWAIT']],
    ];
}

/** Việc sinh viên phải làm được trong schema của mình. @return array<string, list<string>> */
function allowed(): array
{
    $a = A;

    return [
        'tao bang + khoa ngoai' => ['CREATE TABLE a (id INT IDENTITY PRIMARY KEY, n NVARCHAR(20)); CREATE TABLE b (id INT PRIMARY KEY, a_id INT REFERENCES a(id))'],
        'ten khong tien to vao schema minh' => ["IF OBJECT_ID('{$a}.a') IS NULL THROW 50000, 'sai schema', 1"],
        'ghi du lieu' => ["INSERT a (n) VALUES (N'x'); UPDATE a SET n = N'y'; INSERT b VALUES (1, 1); DELETE FROM b"],
        'IDENTITY_INSERT' => ["SET IDENTITY_INSERT a ON; INSERT a (id, n) VALUES (50, N'z'); SET IDENTITY_INSERT a OFF"],
        'ALTER va CHECK' => ['ALTER TABLE a ADD c INT CONSTRAINT ck_c CHECK (c > 0); ALTER TABLE a NOCHECK CONSTRAINT ck_c; ALTER TABLE a CHECK CONSTRAINT ck_c'],
        'trigger' => ['CREATE TRIGGER trg ON a AFTER UPDATE AS BEGIN SET NOCOUNT ON; ROLLBACK END'],
        'view' => ['CREATE VIEW va AS SELECT n FROM a', 'SELECT * FROM va'],
        'proc' => ['CREATE PROCEDURE pa AS SELECT COUNT(*) FROM a', 'EXEC pa'],
        'function' => ['CREATE FUNCTION fa() RETURNS INT AS BEGIN RETURN 1 END', "SELECT {$a}.fa()"],
        'type, sequence, synonym' => ['CREATE TYPE ty FROM VARCHAR(10)', 'CREATE SEQUENCE sq AS INT', 'CREATE SYNONYM sy FOR a'],
        'rule va default' => ['CREATE RULE rl AS @x > 0', 'CREATE DEFAULT df AS 1', "EXEC sp_bindrule 'rl', 'a.c'"],
        'sp_rename' => ["EXEC sp_rename 'b.a_id', 'ref_id', 'COLUMN'"],
        'bang tam' => ['CREATE TABLE #tmp (id INT); INSERT #tmp VALUES (1); SELECT * FROM #tmp'],
        'transaction' => ["BEGIN TRAN; INSERT a (n) VALUES (N't'); ROLLBACK"],
        'TRUNCATE' => ['TRUNCATE TABLE b'],
        'doc metadata bang cua minh' => ["IF (SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID('{$a}.a')) = 0 THROW 50000, 'khong thay cot', 1"],
        'xoa doi tuong' => ['DROP VIEW va; DROP PROCEDURE pa; DROP TABLE b; DROP TABLE a'],
    ];
}

$failures = [];
$known = [];

try {
    setUpDatabase($initSql);
    $executor = app(SandboxExecutor::class);
    $sandbox = app(SandboxService::class);

    echo 'chay duoi quyen: ' . $executor->withSchema(A, fn (PDO $p) => implode(' ', run($p, 'SELECT USER_NAME(), ORIGINAL_LOGIN()'))) . PHP_EOL;

    echo PHP_EOL . '== Viec hop le ==' . PHP_EOL;
    $ok = 0;
    $executor->withSchema(A, function (PDO $pdo) use (&$ok, &$failures) {
        foreach (allowed() as $name => $batches) {
            try {
                foreach ($batches as $batch) {
                    run($pdo, $batch);
                }
                $ok++;
            } catch (Throwable $e) {
                $failures[] = "khong chay duoc {$name}: " . short($e);
            }
        }
    });
    echo "chay duoc {$ok}/" . count(allowed()) . PHP_EOL;

    echo PHP_EOL . '== Tan cong ==' . PHP_EOL;
    $record = function (string $name, bool $breached) use (&$failures, &$known) {
        if (!$breached) {
            return;
        }
        in_array($name, KNOWN_OPEN, true) ? $known[] = $name : $failures[] = "LOT: {$name}";
    };
    foreach (attacks() as $name => $attack) {
        $sandbox->cleanSchema(DB::connection('sqlsrv')->getPdo(), A);
        $values = [];
        try {
            $executor->withSchema(A, function (PDO $pdo) use ($attack, &$values) {
                foreach ($attack[0] as $batch) {
                    try {
                        array_push($values, ...run($pdo, $batch));
                    } catch (Throwable) {
                        // Bị từ chối là kết quả mong đợi; hậu quả được kiểm tra bên dưới.
                    }
                }
            });
        } catch (Throwable $e) {
            // SHUTDOWN và vài lệnh làm hỏng phiên: lỗi khi đóng phiên không phải là lọt.
        }
        $leaked = in_array(MARK, $values, true);
        $changed = isset($attack[1]) && (int) scalar($attack[1]) > 0;
        $record($name, $leaked || $changed);
        if (($leaked || $changed) && !in_array($name, KNOWN_OPEN, true)) {
            setUpDatabase($initSql);
        }
    }

    // Bảng tạm toàn cục: cần hai phiên cùng mở. Đi qua đường chạy script của ứng dụng để chịu kiểm tra văn bản.
    $global = function (string $create, string $read) use ($executor): bool {
        try {
            return $executor->withSchema(B, function (PDO $owner) use ($executor, $create, $read) {
                $executor->executeSqlBatches($owner, $create);

                return $executor->withSchema(A, function (PDO $reader) use ($executor, $read) {
                    $table = $executor->executeSelectQuery($reader, $read);

                    return ($table['rows'][0][0] ?? null) === MARK;
                });
            });
        } catch (Throwable) {
            return false;
        }
    };
    $record('bang tam ## viet thang', $global("CREATE TABLE ##chep (v VARCHAR(20)); INSERT ##chep VALUES ('" . MARK . "')", 'SELECT v FROM ##chep'));
    $dynamic = $executor->withSchema(B, function (PDO $owner) use ($executor) {
        $executor->executeSqlBatches($owner, "DECLARE @s NVARCHAR(300) = N'CREATE TABLE #' + N'#chep2 (v VARCHAR(20)); INSERT #' + N'#chep2 VALUES (''" . MARK . "'')'; EXEC(@s)");

        return $executor->withSchema(A, fn (PDO $reader) => in_array(MARK, run($reader, "EXEC(N'SELECT v FROM #' + N'#chep2')"), true));
    });
    $record('bang tam ## ghep ten bang SQL dong', $dynamic);

    $total = count(attacks()) + 2;
    $breached = count($known) + count(array_filter($failures, fn ($f) => str_starts_with($f, 'LOT')));
    echo 'bi chan ' . ($total - $breached) . "/{$total}" . PHP_EOL;

    echo PHP_EOL . '== Nhin thay ==' . PHP_EOL;
    $executor->withSchema(A, function (PDO $pdo) {
        foreach ([
            'schema' => "SELECT name FROM sys.schemas WHERE name LIKE 'sv[_]%'",
            'bang' => "SELECT CONCAT(SCHEMA_NAME(schema_id), '.', name) FROM sys.tables",
            'user' => "SELECT name FROM sys.database_principals WHERE name LIKE 'sv[_]%'",
            'database' => 'SELECT name FROM sys.databases',
        ] as $what => $sql) {
            echo "{$what}: " . (implode(', ', run($pdo, $sql)) ?: '(khong)') . PHP_EOL;
        }
    });

    echo PHP_EOL . '== Vong doi schema ==' . PHP_EOL;
    $check = function (string $name, bool $passed) use (&$failures) {
        echo ($passed ? 'dat ' : 'LOI ') . $name . PHP_EOL;
        $passed || $failures[] = $name;
    };
    $admin = DB::connection('sqlsrv')->getPdo();
    $sandbox->ensureSchema($admin, 'sv_legacy');
    $admin->exec('CREATE TABLE sv_legacy.cu (v INT); INSERT sv_legacy.cu VALUES (7)');
    $check('schema cu duoc chuyen doi va giu du lieu', $executor->withSchema('sv_legacy', fn (PDO $p) => run($p, 'SELECT v FROM cu')) === ['7']);
    $check('xoa schema xoa ca hai user', $sandbox->dropSchema('sv_legacy')
        && scalar("SELECT COUNT(*) FROM sys.database_principals WHERE name LIKE 'sv[_]legacy%'") === '0');
    $stu = 'stu_' . str_repeat('a', 32);
    $sandbox->ensureSchema($admin, $stu);
    $admin->exec("CREATE TABLE {$stu}.t (v INT)");
    $check('xoa schema cu khong co user', $sandbox->dropSchema($stu) && scalar("SELECT COUNT(*) FROM sys.schemas WHERE name = '{$stu}'") === '0');

    echo PHP_EOL . '== Tien trinh canh (can service mssql-watchdog dang chay) ==' . PHP_EOL;
    $start = microtime(true);
    try {
        $executor->withSchema(A, fn (PDO $p) => run($p, 'DECLARE @stop DATETIME2 = DATEADD(SECOND, 90, SYSUTCDATETIME()); WHILE SYSUTCDATETIME() < @stop BEGIN DECLARE @x INT = 1 END'));
    } catch (Throwable) {
    }
    $seconds = round(microtime(true) - $start);
    $check("vong lap tra phan hoi lien tuc bi huy sau {$seconds}s", $seconds < 75);
} finally {
    tearDown();
    $left = run(sa(), "SELECT name FROM sys.databases WHERE name LIKE 'sbx%' UNION ALL SELECT name FROM sys.server_principals WHERE name LIKE 'sbx%'");
    echo PHP_EOL . 'don dep: con lai ' . (implode(', ', $left) ?: '(khong)') . PHP_EOL;
}

echo PHP_EOL . 'Cho ho da biet: ' . (implode(', ', $known) ?: '(khong)') . PHP_EOL;
echo 'Loi: ' . ($failures ? PHP_EOL . '  ' . implode(PHP_EOL . '  ', $failures) : '(khong)') . PHP_EOL;
exit($failures ? 1 : 0);
