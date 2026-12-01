<?php

namespace App\Services\SqlServer;

use App\Exceptions\SandboxUnavailableException;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/**
 * Nơi duy nhất chạy SQL do người dùng viết (bài làm của sinh viên, script và đáp án của giảng viên).
 *
 * Mỗi schema sandbox có hai user không có login: `<schema>_o` sở hữu schema (không ai mạo danh) và `<schema>_r`
 * chạy mã, chỉ được cấp quyền trên đúng schema đó. Mã chạy trên một kết nối riêng đã `EXECUTE AS USER = '<schema>_r'
 * WITH NO REVERT`, nên SQL Server tự chặn truy cập ngoài schema; kết nối được bỏ ngay sau khi chạy.
 * User được tạo bởi thủ tục có chữ ký `dbo.sandbox_create` (docker/mssql/init-app-login.sql).
 *
 * Không bao giờ chạy mã người dùng trong `dbo` hay bằng kết nối của ứng dụng: việc cần "CSDL trống" dùng
 * {@see withScratch()}.
 */
class SandboxExecutor
{
    /** Số schema tạm dùng chung (mỗi lúc một lượt chạy giữ một schema). */
    private const SCRATCH_SLOTS = 64;
    /** Giây giữ khóa một schema tạm; chỉ hết hạn khi tiến trình chết giữa chừng. */
    private const SCRATCH_LOCK_SECONDS = 600;
    /** Giây chờ khi mọi schema tạm đang bận. */
    private const SCRATCH_WAIT_SECONDS = 20;
    /** Số lần chạy lại một lượt trên schema tạm khi gặp lỗi hạ tầng. */
    private const SCRATCH_ATTEMPTS = 3;
    /** Ký tự tối đa của một script. */
    private const MAX_SCRIPT_LENGTH = 2_000_000;
    /** Byte dữ liệu tối đa đọc về từ một bảng hoặc một kết quả truy vấn. */
    private const MAX_RESULT_BYTES = 10_485_760;
    /** Byte tối đa SQL Server trả về cho một giá trị kiểu (n)varchar(max), varbinary(max). */
    private const MAX_VALUE_BYTES = 262_144;

    /** Hạn chót của từng kết nối sandbox đang mở. */
    private static ?\WeakMap $deadlines = null;

    public function __construct(private readonly SandboxService $sandbox)
    {
    }

    /**
     * Chạy `$work(PDO $pdo)` dưới quyền của schema (tạo schema và user nếu chưa có). Kết nối chỉ dùng trong `$work`.
     *
     * @template T
     * @param  Closure(PDO): T  $work
     * @return T
     */
    public function withSchema(string $schemaName, Closure $work): mixed
    {
        // Không chạy lại ở đây: lượt trên schema của sinh viên cộng dồn, chạy hai lần sẽ cho kết quả khác.
        return SandboxLock::run(function () use ($schemaName, $work) {
            try {
                return $this->runInSchema($schemaName, $work);
            } catch (\Throwable $e) {
                throw $this->unavailableIfInfrastructure($e);
            }
        });
    }

    private function runInSchema(string $schemaName, Closure $work): mixed
    {
        $schema = $this->sandbox->sanitizeSchemaName($schemaName);
        $this->provision($schema);
        $pdo = $this->openAs("{$schema}_r");
        $startedAt = microtime(true);

        try {
            return $work($pdo);
        } catch (\PDOException $e) {
            // Phiên bị tiến trình canh hủy thì driver chỉ báo mất kết nối; đổi thành thông báo người dùng hiểu được.
            // Mất kết nối khi chưa hết hạn lượt chạy thì không phải do bài làm.
            if (microtime(true) - $startedAt >= (int) config('database.connections.sqlsrv.run_timeout')
                && preg_match('/08S0[12]|TCP Provider|Communication link failure|kill state|may have been terminated/i', $e->getMessage())) {
                throw $this->runTimedOut($e);
            }
            throw $e;
        } finally {
            $this->release($pdo);
            unset($pdo);
        }
    }

    /**
     * Chạy `$work(PDO $pdo, string $schema)` trên một schema tạm trống, không ai khác dùng cùng lúc; dọn sạch trước
     * và sau khi chạy. Gặp lỗi hạ tầng thì chạy lại từ đầu trên schema đã dọn, nên `$work` phải chạy lại được.
     *
     * @template T
     * @param  Closure(PDO, string): T  $work
     * @return T
     */
    public function withScratch(Closure $work): mixed
    {
        return SandboxLock::run(function () use ($work) {
            for ($attempt = 1; ; $attempt++) {
                try {
                    return $this->runOnScratch($work);
                } catch (\Throwable $e) {
                    if (!SandboxFailure::isInfrastructure($e) || $attempt >= self::SCRATCH_ATTEMPTS) {
                        throw $this->unavailableIfInfrastructure($e);
                    }
                    report($e);
                    // Kết nối quản trị có thể đã hỏng; lần sau mở lại.
                    DB::purge('sqlsrv');
                    usleep(300_000 * $attempt);
                }
            }
        });
    }

    private function runOnScratch(Closure $work): mixed
    {
        $deadline = microtime(true) + self::SCRATCH_WAIT_SECONDS;
        $lastError = null;

        do {
            // Luôn lấy schema rảnh đầu tiên: SQL Server dùng lại được kế hoạch đã biên dịch cho đúng schema và user
            // đó (chọn ngẫu nhiên làm các truy vấn metadata chậm hơn rõ rệt).
            for ($slot = 0; $slot < self::SCRATCH_SLOTS; $slot++) {
                $lock = Cache::lock("sandbox-scratch:{$slot}", self::SCRATCH_LOCK_SECONDS);
                if (!$lock->get()) {
                    continue;
                }

                $schema = $this->scratchSchemaName($slot);
                try {
                    // Không dọn được thì bỏ qua schema này: không bao giờ chạy trên dữ liệu của lượt trước.
                    $this->sandbox->cleanSchema($this->adminPdo(), $schema);
                } catch (\Throwable $e) {
                    $lock->release();
                    if (SandboxFailure::isInfrastructure($e)) {
                        throw $e;
                    }
                    report($e);
                    $lastError = $e;

                    continue;
                }

                try {
                    return $this->runInSchema($schema, fn (PDO $pdo) => $work($pdo, $schema));
                } finally {
                    try {
                        $this->sandbox->cleanSchema($this->adminPdo(), $schema);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                    $lock->release();
                }
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        throw new SandboxUnavailableException($lastError);
    }

    private function unavailableIfInfrastructure(\Throwable $e): \Throwable
    {
        if ($e instanceof SandboxUnavailableException || !SandboxFailure::isInfrastructure($e)) {
            return $e;
        }
        report($e);

        return new SandboxUnavailableException($e);
    }

    public function scratchSchemaName(int $slot): string
    {
        // Cùng mẫu tên với schema tạm mà chức năng dọn sandbox nhận ra (`exp_` + 20 ký tự hex).
        return 'exp_' . substr(sha1("scratch-{$slot}"), 0, 20);
    }

    /** Run SQL Server script batches separated by GO. */
    public function executeSqlBatches(PDO $pdo, string $script): void
    {
        if (trim($script) === '') {
            return;
        }

        $this->assertAllowedScript($script);

        // Strip USE statements at line starts
        $script = preg_replace('/^\s*USE\s+[^;\n]+;?/mi', '', $script);

        foreach ($this->splitSqlBatches($script) as $batch) {
            $batch = trim($batch);
            if ($batch !== '') {
                $this->limitNextStatement($pdo);
                $pdo->exec($batch);
            }
        }
    }

    /**
     * Như executeSqlBatches nhưng ghi lại số dòng của từng câu lệnh, để workspace hiện "(n rows affected)" như SSMS.
     *
     * Số dòng được ghi vào $rowCounts theo thứ tự chạy, kể cả khi một câu sau đó lỗi (ngoại lệ vẫn được ném ra như cũ).
     * Với pdo_sqlsrv, mỗi câu INSERT/UPDATE/DELETE/MERGE/SELECT là một rowset riêng; câu PRINT cho -1 (bỏ qua).
     * Batch chỉ có DDL (CREATE/ALTER/DROP) cũng trả về đúng một rowset 0, giống UPDATE không trúng dòng nào, nên số 0
     * chỉ được ghi khi batch có lệnh DML (không tính ON DELETE/ON UPDATE của khóa ngoại).
     *
     * @param  list<int>  $rowCounts
     */
    public function executeSqlBatchesCountingRows(PDO $pdo, string $script, array &$rowCounts): void
    {
        if (trim($script) === '') {
            return;
        }

        $this->assertAllowedScript($script);
        $script = preg_replace('/^\s*USE\s+[^;\n]+;?/mi', '', $script);

        foreach ($this->splitSqlBatches($script) as $batch) {
            $batch = trim($batch);
            if ($batch === '') {
                continue;
            }
            $this->limitNextStatement($pdo);
            $code = preg_replace(["/'(?:[^']|'')*'/", '/--[^\n]*/', '/\/\*.*?\*\//s'], ' ', $batch);
            $hasDml = (bool) preg_match('/(?<!\bON\s)\b(INSERT|UPDATE|DELETE|MERGE|SELECT)\b/i', $code);

            $stmt = $pdo->query($batch);
            do {
                if ($stmt->columnCount() > 0) {
                    // Chỉ đếm, không giữ cả kết quả trong bộ nhớ.
                    $count = 0;
                    $bytes = 0;
                    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                        $count++;
                        $this->consumeResultBudget($pdo, $row, $bytes);
                    }
                    $rowCounts[] = $count;
                    continue;
                }
                $count = $stmt->rowCount();
                if ($count > 0 || ($count === 0 && $hasDml)) {
                    $rowCounts[] = $count;
                }
            } while ($stmt->nextRowset());
        }
    }

    /** Run a SELECT query and return a DataTable structure with executionTimeMs. */
    public function executeSelectQuery(PDO $pdo, string $query, int $rowLimit = 1000, bool $strictRowLimit = false): array
    {
        $cleanQuery = $this->prepareQuery($query);
        if ($cleanQuery === '') {
            throw new RuntimeException('Each SQL solution must be a SELECT query.');
        }

        // Strip comments safely and allow leading SET <option> / DECLARE @var statements before SELECT/WITH
        $strippedComments = $this->stripSqlComments($cleanQuery);
        $remaining = ltrim($strippedComments);
        $leadingStmtPattern = '/^(?:SET\s+(?:DATEFORMAT|NOCOUNT|ANSI_NULLS|QUOTED_IDENTIFIER|ARITHABORT|NUMERIC_ROUNDABORT|CONCAT_NULL_YIELDS_NULL|LANGUAGE|LOCK_TIMEOUT|TEXTSIZE)\b[^;]*;|DECLARE\s+@[A-Za-z0-9_]+\b[^;]*;)\s*/i';
        while (preg_match($leadingStmtPattern, $remaining, $m)) {
            $remaining = ltrim(substr($remaining, strlen($m[0])));
        }
        if (!preg_match('/^\s*(SELECT|WITH)\b/i', $remaining)
            || preg_match('/;\s*(?:INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|EXEC|EXECUTE|MERGE|GRANT|REVOKE)\b/i', $remaining)) {
            throw new RuntimeException('Each SQL solution must be a SELECT query.');
        }

        $this->assertAllowedScript($cleanQuery);
        $this->limitNextStatement($pdo);

        $start = microtime(true);
        $stmt = $pdo->query($cleanQuery);
        $columns = [];
        $rows = [];

        if ($stmt) {
            do {
                $colCount = $stmt->columnCount();
                if ($colCount > 0) {
                    $columns = [];
                    $rows = [];
                    for ($i = 0; $i < $colCount; $i++) {
                        $meta = $stmt->getColumnMeta($i);
                        $colName = trim((string) ($meta['name'] ?? ''));
                        $columns[] = $colName !== '' ? $colName : ('col_' . ($i + 1));
                    }
                    $bytes = 0;
                    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                        if (count($rows) >= $rowLimit) {
                            // Đủ số dòng cần đọc: hủy phần còn lại thay vì đọc hết.
                            $stmt->closeCursor();
                            if ($strictRowLimit) {
                                throw new RuntimeException("Query result has more than {$rowLimit} rows; it is too large to compare.");
                            }
                            break 2;
                        }
                        $this->consumeResultBudget($pdo, $row, $bytes);
                        $rows[] = $row;
                    }
                }
            } while ($stmt->nextRowset());
        }

        $elapsedMs = round((microtime(true) - $start) * 1000, 3);

        return [
            'name'            => 'Result',
            'columns'         => $columns,
            'rows'            => $rows,
            'executionTimeMs' => max($elapsedMs, 0.1),
        ];
    }

    /**
     * Cộng dung lượng một dòng vừa đọc vào `$bytes`; quá giới hạn hoặc quá hạn của lượt chạy thì dừng.
     *
     * @param  array<int, mixed>  $row
     */
    public function consumeResultBudget(PDO $pdo, array $row, int &$bytes): void
    {
        foreach ($row as $value) {
            $bytes += is_string($value) ? strlen($value) : 8;
        }
        if ($bytes > self::MAX_RESULT_BYTES) {
            throw new RuntimeException('Kết quả quá lớn (hơn ' . intdiv(self::MAX_RESULT_BYTES, 1_048_576) . ' MB).');
        }
        $deadline = self::$deadlines[$pdo] ?? null;
        if ($deadline !== null && microtime(true) > $deadline) {
            throw $this->runTimedOut();
        }
    }

    /** Thời gian chờ của lệnh sắp chạy không vượt phần còn lại của cả lượt chạy. */
    private function limitNextStatement(PDO $pdo): void
    {
        $deadline = self::$deadlines[$pdo] ?? null;
        if ($deadline === null) {
            return;
        }
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw $this->runTimedOut();
        }
        $perStatement = (int) config('database.connections.sqlsrv.query_timeout');
        $seconds = (int) ceil($remaining);
        $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $perStatement > 0 ? min($perStatement, $seconds) : $seconds);
    }

    private function runTimedOut(?\Throwable $previous = null): RuntimeException
    {
        $seconds = (int) config('database.connections.sqlsrv.run_timeout');

        return new RuntimeException("Lượt chạy vượt quá {$seconds} giây.", 0, $previous);
    }

    private function assertAllowedScript(string $script): void
    {
        if (strlen($script) > self::MAX_SCRIPT_LENGTH) {
            throw new RuntimeException('Script quá dài.');
        }
        // Bảng tạm toàn cục nhìn thấy được từ mọi phiên, có thể dùng để chuyển bài cho nhau. Đây chỉ là chặn theo
        // văn bản (tên ghép bằng SQL động vẫn lọt): SQL Server không có quyền hay trigger nào cấm được bảng tạm.
        if (str_contains($this->stripSqlComments($script), '##')) {
            throw new RuntimeException('Bảng tạm toàn cục (##) không được dùng trong hệ thống.');
        }
    }

    private function adminPdo(): PDO
    {
        return DB::connection('sqlsrv')->getPdo();
    }

    /** Tạo (hoặc chuyển đổi) schema và hai user của nó. Chạy lại không đổi gì. */
    private function provision(string $schema): void
    {
        $this->retryOnContention(function () use ($schema) {
            // Có thể phải xếp hàng sau các lượt tạo khác, nên chờ lâu hơn truy vấn thường.
            $statement = $this->adminPdo()->prepare('EXEC dbo.sandbox_create ?', [PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 40]);
            $statement->execute([$schema]);
            while ($statement->nextRowset()) {
            }
        });
    }

    /** Kết nối mới, không dùng pool, đã chuyển hẳn sang user chạy mã. Không chuyển được thì không trả kết nối. */
    private function openAs(string $user): PDO
    {
        return $this->retryOnContention(function () use ($user) {
            // Tên ứng dụng để tiến trình canh (docker/mssql/watchdog.sql) nhận ra phiên chạy mã người dùng.
            $config = array_merge(config('database.connections.sqlsrv'), ['pooling' => false, 'appname' => 'isql_sandbox']);
            $pdo = app('db.factory')->make($config, 'sqlsrv_sandbox')->getPdo();

            $pdo->exec('EXECUTE AS USER = ' . $pdo->quote($user) . ' WITH NO REVERT');
            $current = (string) $pdo->query('SELECT USER_NAME()')->fetchColumn();
            if (strcasecmp($current, $user) !== 0) {
                throw new RuntimeException('Không chuyển được sang user sandbox.');
            }
            $pdo->exec('SET TEXTSIZE ' . self::MAX_VALUE_BYTES);
            $runTimeout = (int) config('database.connections.sqlsrv.run_timeout');
            if ($runTimeout > 0) {
                self::$deadlines ??= new \WeakMap();
                self::$deadlines[$pdo] = microtime(true) + $runTimeout;
            }

            return $pdo;
        });
    }

    /**
     * Làm lại một bước chuẩn bị khi đụng khóa với lượt khác (cả lớp bắt đầu bài cùng lúc). Chỉ dùng cho bước chạy lại
     * được và chưa chạy mã người dùng.
     *
     * @template T
     * @param  Closure(): T  $work
     * @return T
     */
    private function retryOnContention(Closure $work): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $work();
            } catch (\PDOException $e) {
                if ($attempt >= 6 || !preg_match('/deadlock|time ?out|Cannot open database/i', $e->getMessage())) {
                    throw $e;
                }
                usleep(random_int(100_000, 400_000) * $attempt);
            }
        }
    }

    /** Hủy giao dịch còn dở để nhả khóa ngay, kể cả khi còn tham chiếu giữ kết nối (ví dụ trong ngoại lệ). */
    private function release(PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\Throwable) {
        }
        // Script của người dùng có thể để lại NOEXEC/PARSEONLY khiến lệnh sau không chạy.
        foreach (['SET NOEXEC OFF', 'SET PARSEONLY OFF', 'IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION'] as $sql) {
            try {
                $pdo->exec($sql);
            } catch (\Throwable) {
            }
        }
    }

    /** Split SQL Server batches on standalone GO lines outside string literals and comments. */
    private function splitSqlBatches(string $script): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $script);
        $batches = [];
        $current = [];
        $inString = false;
        $inBlockComment = false;

        foreach ($lines as $line) {
            if (!$inString && !$inBlockComment && preg_match('/^[ \t]*GO[ \t]*(?:--.*)?$/i', $line)) {
                $batches[] = implode("\n", $current);
                $current = [];
                continue;
            }

            $current[] = $line;
            $len = strlen($line);
            $inLineComment = false;
            for ($i = 0; $i < $len; $i++) {
                $ch = $line[$i];
                $next = $i + 1 < $len ? $line[$i + 1] : '';

                if ($inLineComment) {
                    break;
                }
                if ($inBlockComment) {
                    if ($ch === '*' && $next === '/') {
                        $inBlockComment = false;
                        $i++;
                    }
                    continue;
                }
                if ($inString) {
                    if ($ch === "'" && $next === "'") {
                        $i++;
                        continue;
                    }
                    if ($ch === "'") {
                        $inString = false;
                    }
                    continue;
                }

                if ($ch === '-' && $next === '-') {
                    $inLineComment = true;
                    break;
                }
                if ($ch === '/' && $next === '*') {
                    $inBlockComment = true;
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    $inString = true;
                }
            }
        }

        if (!empty($current)) {
            $batches[] = implode("\n", $current);
        }

        return $batches;
    }

    /** Strip SQL comments outside string literals. */
    private function stripSqlComments(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        $inString = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n" || $ch === "\r") {
                    $inLineComment = false;
                    $out .= $ch;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                    $out .= ' ';
                }
                continue;
            }
            if ($inString) {
                $out .= $ch;
                if ($ch === "'" && $next === "'") {
                    $out .= $next;
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    $inString = false;
                }
                continue;
            }

            if ($ch === '-' && $next === '-') {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
            if ($ch === "'") {
                $inString = true;
            }
            $out .= $ch;
        }

        return $out;
    }

    /** Clean and prepare reference query for SQL Server execution. */
    private function prepareQuery(string $query): string
    {
        $query = preg_replace('/^\s*USE\s+[^;\n]+;?/mi', '', $query);
        $query = preg_replace('/^\s*GO\s*$/mi', '', $query);

        return trim(rtrim(trim($query), ';'));
    }
}
