<?php

namespace App\Services;

use App\Exceptions\ReferenceSolutionException;
use App\Models\Assignment;
use App\Models\AssignmentProblem;
use App\Models\Problem;
use App\Models\ProblemSqlSolution;
use App\Models\ProblemStageExercise;
use App\Models\Submission;
use App\Models\TestCase;
use App\Models\TestCaseScript;
use App\Models\User;
use App\Services\Access\StaffAccess;
use App\Models\WorkspaceSubmissionResult;
use App\Services\Grading\QuestionScoring;
use App\Services\SqlServer\SandboxLock;
use App\Services\SqlServer\SandboxFailure;
use App\Services\SqlServer\QueryRewriter;
use App\Services\SqlServer\SandboxExecutor;
use App\Services\SqlServer\SandboxService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProblemWorkspaceService
{
    protected function executor(): SandboxExecutor
    {
        return app(SandboxExecutor::class);
    }

    protected function sandbox(): SandboxService
    {
        return app(SandboxService::class);
    }

    protected function rewriter(): QueryRewriter
    {
        return app(QueryRewriter::class);
    }

    /**
     * Read executed schema metadata from a sandbox schema.
     */
    public function readWorkspaceSchema(\PDO $pdo, string $schema): array
    {
        $safeSchema = $this->sandbox()->sanitizeSchemaName($schema);
        $quotedSchema = $pdo->quote($safeSchema);

        $stmt = $pdo->query("
            SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE, c.IS_NULLABLE,
                   c.CHARACTER_MAXIMUM_LENGTH, c.NUMERIC_PRECISION, c.NUMERIC_SCALE
            FROM INFORMATION_SCHEMA.COLUMNS c
            JOIN sys.tables st ON st.name = c.TABLE_NAME AND SCHEMA_NAME(st.schema_id) = c.TABLE_SCHEMA
            WHERE c.TABLE_SCHEMA = {$quotedSchema} AND st.is_ms_shipped = 0
            ORDER BY st.create_date, st.object_id, c.ORDINAL_POSITION
        ");
        $columnRows = $stmt ? $stmt->fetchAll(\PDO::FETCH_NUM) : [];

        $tables = [];
        $flatColumns = [];
        foreach ($columnRows as $row) {
            [$name, $column, $dataType, $nullable, $length, $precision, $scale] = $row;
            $formattedType = $dataType;
            if ($length !== null) {
                $formattedType .= '(' . ((int) $length === -1 ? 'MAX' : $length) . ')';
            } elseif (in_array(strtolower((string) $dataType), ['decimal', 'numeric'], true) && $precision !== null) {
                $formattedType .= '(' . $precision . ',' . ($scale ?? 0) . ')';
            }
            if (!isset($tables[$name])) {
                $tables[$name] = [
                    'name'        => $name,
                    'columns'     => [],
                    'constraints' => [],
                    'primaryKeys' => [],
                    'foreignKeys' => [],
                ];
            }
            $tables[$name]['columns'][] = [
                'name'        => $column,
                'type'        => $formattedType,
                'constraints' => $nullable === 'NO' ? 'NOT NULL' : 'NULL',
            ];
            $flatColumns[] = [$name, $column, $dataType, $nullable];
        }

        // Primary Keys
        $pkStmt = $pdo->query("
            SELECT k.TABLE_NAME, k.COLUMN_NAME
            FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS t
            JOIN INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
              ON t.CONSTRAINT_CATALOG = k.CONSTRAINT_CATALOG
             AND t.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
             AND t.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            WHERE t.TABLE_SCHEMA = {$quotedSchema} AND t.CONSTRAINT_TYPE = 'PRIMARY KEY'
            ORDER BY k.TABLE_NAME, k.ORDINAL_POSITION
        ");
        if ($pkStmt) {
            foreach ($pkStmt->fetchAll(\PDO::FETCH_NUM) as [$name, $column]) {
                if (isset($tables[$name])) {
                    $tables[$name]['primaryKeys'][] = $column;
                }
            }
        }

        // Check Constraints
        $ccStmt = $pdo->query("
            SELECT t.name, cc.definition, cc.is_disabled, cc.is_not_trusted
            FROM sys.check_constraints cc
            JOIN sys.tables t ON cc.parent_object_id = t.object_id
            WHERE SCHEMA_NAME(t.schema_id) = {$quotedSchema} AND t.is_ms_shipped = 0
            ORDER BY t.name, cc.name
        ");
        if ($ccStmt) {
            foreach ($ccStmt->fetchAll(\PDO::FETCH_NUM) as [$name, $definition, $disabled, $untrusted]) {
                if (isset($tables[$name])) {
                    $tables[$name]['constraints'][] = 'CHECK ' . ($definition ?? '') . '|disabled:' . ((int) $disabled) . '|untrusted:' . ((int) $untrusted);
                }
            }
        }

        // Foreign Keys
        $fkStmt = $pdo->query("
            SELECT t.name, c.name, rt.name, rc.name, fk.name, fk.is_disabled, fk.is_not_trusted,
                   fk.delete_referential_action_desc, fk.update_referential_action_desc
            FROM sys.foreign_key_columns fkc
            JOIN sys.foreign_keys fk ON fk.object_id = fkc.constraint_object_id
            JOIN sys.tables t ON t.object_id = fkc.parent_object_id
            JOIN sys.columns c ON c.object_id = t.object_id AND c.column_id = fkc.parent_column_id
            JOIN sys.tables rt ON rt.object_id = fkc.referenced_object_id
            JOIN sys.columns rc ON rc.object_id = rt.object_id AND rc.column_id = fkc.referenced_column_id
            WHERE SCHEMA_NAME(t.schema_id) = {$quotedSchema} AND t.is_ms_shipped = 0
            ORDER BY t.name, fk.name, fkc.constraint_column_id
        ");
        if ($fkStmt) {
            $relationships = [];
            foreach ($fkStmt->fetchAll(\PDO::FETCH_NUM) as [$name, $column, $target, $targetColumn, $constraint, $disabled, $untrusted, $onDelete, $onUpdate]) {
                if (!isset($tables[$name])) {
                    continue;
                }
                $key = $name . '|' . $constraint;
                if (!isset($relationships[$key])) {
                    $relationships[$key] = [
                        'columns'           => [],
                        'referencedTable'   => $target,
                        'referencedColumns' => [],
                        'isDisabled'        => (bool) $disabled,
                        'isNotTrusted'      => (bool) $untrusted,
                        'onDelete'          => $onDelete,
                        'onUpdate'          => $onUpdate,
                    ];
                }
                $relationships[$key]['columns'][] = $column;
                $relationships[$key]['referencedColumns'][] = $targetColumn;
            }
            foreach ($relationships as $key => $rel) {
                [$name] = explode('|', $key, 2);
                $tables[$name]['foreignKeys'][] = $rel;
            }
        }

        // Default Constraints
        $dcStmt = $pdo->query("
            SELECT t.name, c.name, dc.definition
            FROM sys.default_constraints dc
            JOIN sys.tables t ON dc.parent_object_id = t.object_id
            JOIN sys.columns c ON c.object_id = t.object_id AND c.column_id = dc.parent_column_id
            WHERE SCHEMA_NAME(t.schema_id) = {$quotedSchema} AND t.is_ms_shipped = 0
            ORDER BY t.name, c.column_id
        ");
        if ($dcStmt) {
            foreach ($dcStmt->fetchAll(\PDO::FETCH_NUM) as [$name, $column, $definition]) {
                if (isset($tables[$name])) {
                    $tables[$name]['constraints'][] = "DEFAULT [{$column}] = {$definition}";
                }
            }
        }

        // Unique Constraints
        $uqStmt = $pdo->query("
            SELECT t.name, i.index_id, c.name, i.is_disabled
            FROM sys.indexes i
            JOIN sys.tables t ON t.object_id = i.object_id
            JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
            JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
            WHERE SCHEMA_NAME(t.schema_id) = {$quotedSchema} AND t.is_ms_shipped = 0 AND i.is_unique_constraint = 1 AND ic.key_ordinal > 0
            ORDER BY t.name, i.index_id, ic.key_ordinal
        ");
        if ($uqStmt) {
            $uniqueKeys = [];
            foreach ($uqStmt->fetchAll(\PDO::FETCH_NUM) as [$name, $indexId, $column, $disabled]) {
                $uKey = $name . '|' . $indexId . '|' . ((int) $disabled);
                $uniqueKeys[$uKey][] = $column;
            }
            foreach ($uniqueKeys as $uKey => $keyCols) {
                [$name, , $disabled] = explode('|', $uKey);
                if (isset($tables[$name])) {
                    usort($keyCols, 'strcasecmp');
                    $names = implode(',', array_map(fn ($col) => "[{$col}]", $keyCols));
                    $tables[$name]['constraints'][] = "UNIQUE ({$names})|disabled:{$disabled}";
                }
            }
        }

        return [array_values($tables), $flatColumns];
    }

    /**
     * Read table rows of a sandbox schema for each table in schemaTables.
     */
    public function readWorkspaceTables(\PDO $pdo, array $schemaTables, int $rowLimit, bool $strict, string $schema): array
    {
        $safeSchema = $this->sandbox()->sanitizeSchemaName($schema);
        $tables = [];
        foreach ($schemaTables as $definition) {
            $name = $definition['name'];
            $quoted = str_replace(']', ']]', $name);
            $limitPlusOne = $rowLimit + 1;
            $stmt = $pdo->query("SELECT TOP ({$limitPlusOne}) * FROM [{$safeSchema}].[{$quoted}]");
            $columns = [];
            $rows = [];
            if ($stmt) {
                $colCount = $stmt->columnCount();
                for ($i = 0; $i < $colCount; $i++) {
                    $meta = $stmt->getColumnMeta($i);
                    $colName = trim((string) ($meta['name'] ?? ''));
                    $columns[] = $colName !== '' ? $colName : ('col_' . ($i + 1));
                }
                $bytes = 0;
                while ($row = $stmt->fetch(\PDO::FETCH_NUM)) {
                    $this->executor()->consumeResultBudget($pdo, $row, $bytes);
                    $rows[] = $row;
                }
            }
            if ($strict && count($rows) > $rowLimit) {
                throw new \RuntimeException("Table {$name} has more than {$rowLimit} rows; it is too large to preview or compare.");
            }
            $tables[] = [
                'name'    => $name,
                'columns' => $columns,
                'rows'    => array_slice($rows, 0, $rowLimit),
            ];
        }
        return $tables;
    }

    /**
     * Compare schema before and after DDL execution.
     */
    public function computeSchemaChanges(array $before, array $after): array
    {
        $previous = [];
        foreach ($before as $t) {
            $previous[$t['name']] = $t;
        }
        $current = [];
        foreach ($after as $t) {
            $current[$t['name']] = $t;
        }

        $changes = [];
        foreach ($current as $name => $table) {
            if (!isset($previous[$name])) {
                $changes[] = ['name' => $name, 'change' => 'created', 'before' => null, 'table' => $table];
            } elseif ($table != $previous[$name]) {
                $changes[] = ['name' => $name, 'change' => 'modified', 'before' => $previous[$name], 'table' => $table];
            }
        }
        foreach ($previous as $name => $table) {
            if (!isset($current[$name])) {
                $changes[] = ['name' => $name, 'change' => 'dropped', 'before' => $table, 'table' => null];
            }
        }

        return $changes;
    }

    /**
     * So sánh cấu trúc hai schema, không phụ thuộc thứ tự bảng (khóa theo tên bảng viết thường).
     * Khóa ngoại, CHECK, DEFAULT, UNIQUE được sắp theo nội dung nên tên ràng buộc và thứ tự tạo không ảnh hưởng.
     * Thứ tự cột (và cột khóa chính) chỉ được tính khi `$checkColumnOrder` = true (tùy chọn của câu DDL).
     */
    public function schemasMatch(array $actual, array $expected, bool $checkColumnOrder = false): bool
    {
        return $this->normalizeSchemaForCompare($actual, $checkColumnOrder) == $this->normalizeSchemaForCompare($expected, $checkColumnOrder);
    }

    private function normalizeSchemaForCompare(array $tables, bool $checkColumnOrder): array
    {
        $sortByJson = function (array $items): array {
            $items = array_values($items);
            usort($items, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));
            return $items;
        };

        $map = [];
        foreach ($tables as $t) {
            $key = strtolower((string) ($t['name'] ?? ''));
            $columns = array_values($t['columns'] ?? []);
            $primaryKeys = array_values($t['primaryKeys'] ?? []);
            if (!$checkColumnOrder) {
                usort($columns, fn ($a, $b) => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
                sort($primaryKeys);
            }
            $map[$key] = [
                'name'        => $key,
                'columns'     => $columns,
                'primaryKeys' => $primaryKeys,
                'foreignKeys' => $sortByJson($t['foreignKeys'] ?? []),
                'constraints' => $sortByJson($t['constraints'] ?? []),
            ];
        }
        ksort($map);

        return $map;
    }

    /**
     * DML: dữ liệu khớp đáp án khi mọi bảng có trong kết quả đáp án đều có ở bài làm với cùng cột và cùng các dòng
     * (không tính thứ tự dòng). Bảng bài làm tạo thêm (bảng tạm...) bị bỏ qua; thiếu bảng hoặc khác dữ liệu là sai.
     */
    public function dataMatchesExpected(array $expectedTables, array $actualTables): bool
    {
        $actualByName = [];
        foreach ($actualTables as $t) {
            $actualByName[strtolower((string) ($t['name'] ?? ''))] = $t;
        }
        foreach ($expectedTables as $t) {
            $name = strtolower((string) ($t['name'] ?? ''));
            $other = $actualByName[$name] ?? null;
            if ($other === null || $this->tableFingerprint($t) !== $this->tableFingerprint($other)) {
                return false;
            }
        }

        return true;
    }

    /** Dấu vân tay một bảng: tên cột (viết thường, theo thứ tự) + các dòng đã sắp (không tính thứ tự dòng). */
    private function tableFingerprint(array $table): string
    {
        $columns = array_map(fn ($c) => strtolower((string) $c), $table['columns'] ?? []);
        $rows = array_map(fn ($r) => json_encode(array_values((array) $r)), $table['rows'] ?? []);
        sort($rows);

        return json_encode([$columns, $rows]);
    }

    /** Dấu vân tay toàn bộ dữ liệu (mọi bảng) sau một kịch bản trigger; dùng để so giá trị mà không trả dữ liệu ra ngoài. */
    private function dataFingerprint(array $tables): string
    {
        $parts = [];
        foreach ($tables as $t) {
            $parts[strtolower((string) ($t['name'] ?? ''))] = $this->tableFingerprint($t);
        }
        ksort($parts);

        return md5(json_encode($parts));
    }

    /**
     * Compare table data before and after DML execution.
     */
    public function computeDataChanges(array $before, array $after): array
    {
        $previous = [];
        foreach ($before as $t) {
            $previous[$t['name']] = $t;
        }
        $current = [];
        foreach ($after as $t) {
            $current[$t['name']] = $t;
        }

        $serializeRows = function (array $rows): array {
            $serialized = array_map(fn ($r) => json_encode($r), $rows);
            sort($serialized);
            return $serialized;
        };

        $changes = [];
        foreach ($current as $name => $table) {
            if (!isset($previous[$name])) {
                $changes[] = ['name' => $name, 'change' => 'created', 'before' => null, 'table' => $table];
            } elseif ($table['columns'] !== $previous[$name]['columns'] || $serializeRows($table['rows']) !== $serializeRows($previous[$name]['rows'])) {
                $changes[] = ['name' => $name, 'change' => 'modified', 'before' => $previous[$name], 'table' => $table];
            }
        }
        foreach ($previous as $name => $table) {
            if (!isset($current[$name])) {
                $changes[] = ['name' => $name, 'change' => 'dropped', 'before' => $table, 'table' => null];
            }
        }

        return $changes;
    }

    /**
     * Validate DQL reference solution or prepare starting database for preview.
     */
    public function validateSolution(array $data): array
    {
        $schemaSql = (string) ($data['schema'] ?? $data['schema_sql'] ?? '');
        $seedData = (string) ($data['seedData'] ?? $data['seed_data'] ?? '');
        $setupSql = (string) ($data['setupSql'] ?? $data['setup_sql'] ?? '');
        $prepareOnly = (bool) ($data['prepareOnly'] ?? $data['prepare_only'] ?? false);
        $referenceSolution = (string) ($data['referenceSolution'] ?? $data['reference_solution'] ?? '');

        if (!$prepareOnly && trim($referenceSolution) === '') {
            return [
                'status'  => 'Error',
                'message' => 'Reference solution cannot be empty.',
            ];
        }

        try {
            return $this->executor()->withScratch(function (\PDO $pdo, string $schema) use ($schemaSql, $seedData, $setupSql, $prepareOnly, $referenceSolution) {
                $known = $this->rewriter()->extractTableNames("{$schemaSql}\n{$setupSql}");
                $rewrite = fn (string $sql) => $this->rewriter()->rewrite($sql, $schema, $known);

                $pdo->beginTransaction();
                try {
                    $this->executor()->executeSqlBatches($pdo, $rewrite($schemaSql));
                    $this->executor()->executeSqlBatches($pdo, $rewrite($seedData));
                    $this->executor()->executeSqlBatches($pdo, $rewrite($setupSql));
                    $known = array_values(array_unique(array_merge($known, $this->sandbox()->listTables($pdo, $schema))));

                    if ($prepareOnly) {
                        [$schemaTables] = $this->readWorkspaceSchema($pdo, $schema);
                        $tables = $this->readWorkspaceTables($pdo, $schemaTables, 100, false, $schema);

                        return [
                            'status'          => 'Success',
                            'message'         => 'SQL executed successfully.',
                            'table'           => null,
                            'tables'          => $tables,
                            'schemaTables'    => $schemaTables,
                            'executionTimeMs' => 1.0,
                        ];
                    }

                    $tableResult = $this->executor()->executeSelectQuery($pdo, $this->rewriter()->rewrite($referenceSolution, $schema, $known), 10000, true);

                    return [
                        'status'          => 'Success',
                        'message'         => 'Validated successfully.',
                        'table'           => $tableResult,
                        'executionTimeMs' => $tableResult['executionTimeMs'],
                    ];
                } finally {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            });
        } catch (\Throwable $e) {
            SandboxFailure::rethrow($e);
            return [
                'status'  => 'Error',
                'message' => $e->getMessage(),
            ];
        }
    }

    /** Tăng khi đổi cách chạy, đọc kết quả hoặc so sánh, để bản lưu cũ không còn được dùng. */
    private const REFERENCE_CACHE_VERSION = 1;
    /** Hàm cho kết quả đổi theo thời điểm chạy: script có chúng thì không lưu kết quả đáp án. */
    private const VOLATILE_SQL = '/\b(GETDATE|GETUTCDATE|SYSDATETIME|SYSUTCDATETIME|SYSDATETIMEOFFSET|CURRENT_TIMESTAMP|CURRENT_DATE|NEWID|NEWSEQUENTIALID|RAND|CRYPT_GEN_RANDOM)\b/i';

    /**
     * Kết quả đáp án của một câu DDL/DML/TRIGGER để so với bài làm; mọi đường chấm đều đi qua đây. Đáp án cho cùng một
     * kết quả với mọi sinh viên nên được tính một lần rồi lưu, khóa là toàn bộ đầu vào của lượt chạy (sửa câu hỏi thì
     * khóa đổi theo). Chỉ lưu lượt chạy thành công.
     *
     * @param  array<string, mixed>  $data  tham số của {@see validateStage()}, `question.answer` là đáp án
     *
     * @throws ReferenceSolutionException đáp án hoặc dữ liệu dựng câu hỏi không chạy được
     */
    public function referenceStageRun(array $data): array
    {
        $question = is_array($data['question'] ?? null) ? $data['question'] : [];
        $inputs = [
            strtoupper((string) ($data['part'] ?? '')),
            (string) ($data['schema'] ?? ''),
            (string) ($data['seedData'] ?? ''),
            (string) ($question['startFrom'] ?? ''),
            (string) ($question['setupDdl'] ?? ''),
            (string) ($question['setupDml'] ?? ''),
            (string) ($question['answer'] ?? ''),
            array_values((array) ($question['probes'] ?? [])),
        ];
        $encoded = json_encode($inputs, JSON_INVALID_UTF8_SUBSTITUTE);
        $key = preg_match(self::VOLATILE_SQL, $encoded)
            ? null
            : 'stage-expected:' . self::REFERENCE_CACHE_VERSION . ':' . hash('sha256', $encoded);

        if ($key !== null && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $run = $this->validateStage($data);

        $failure = ($run['status'] ?? '') === 'Error' ? (string) ($run['message'] ?? 'Error') : null;
        foreach ($run['scenarios'] ?? [] as $scenario) {
            if ($failure === null && empty($scenario['ok'])) {
                $failure = (string) ($scenario['message'] ?? 'Scenario failed.');
            }
        }
        if ($failure !== null) {
            throw new ReferenceSolutionException($inputs[0] . ' ' . ($question['id'] ?? '') . ': ' . $failure);
        }

        if ($key !== null) {
            Cache::put($key, $run, now()->addDay());
        }

        return $run;
    }

    /**
     * Validate a DDL, DML, or TRIGGER stage question (POST /api/problems/validate-stage).
     */
    public function validateStage(array $data, ?string $schemaName = null, bool $persist = false, bool $isolated = false): array
    {
        $part = strtoupper((string) ($data['part'] ?? 'DDL'));
        $schemaSql = (string) ($data['schema'] ?? $data['schema_sql'] ?? '');
        $seedData = (string) ($data['seedData'] ?? $data['seed_data'] ?? '');
        $prepareOnly = (bool) ($data['prepareOnly'] ?? $data['prepare_only'] ?? false);
        $question = is_array($data['question'] ?? null) ? $data['question'] : [];

        $answer = (string) ($question['answer'] ?? '');
        $startFrom = (string) ($question['startFrom'] ?? $question['start_from'] ?? 'provided');
        $setupDdl = (string) ($question['setupDdl'] ?? $question['setup_ddl'] ?? '');
        $setupDml = (string) ($question['setupDml'] ?? $question['setup_dml'] ?? '');
        $probes = is_array($question['probes'] ?? null) ? array_values(array_filter(array_map('trim', $question['probes']))) : [];

        if (!$prepareOnly && trim($answer) === '') {
            return [
                'status'  => 'Error',
                'message' => 'Add a reference answer before running this question.',
            ];
        }

        // Chỉ câu DDL chạy thường trong workspace (có schema, persist, không isolated) làm việc trên schema của sinh
        // viên, theo kiểu "cộng dồn": chỉ dựng trạng thái xuất phát khi schema còn trống, các lần sau chạy tiếp script
        // trên những gì đang có. Mọi trường hợp khác (DML, Trigger, xem trước, chấm điểm, soạn bài) dựng lại từ đầu
        // trên một schema tạm và không đụng schema của sinh viên.
        $cumulative = $schemaName !== null && $persist && !$isolated && !$prepareOnly && $part === 'DDL';
        // Không có schema sinh viên thì cả lượt chạy nằm trong một giao dịch rồi hủy.
        $useTransaction = $schemaName === null;
        $onSandbox = fn (\Closure $work) => $cumulative
            ? $this->executor()->withSchema($schemaName, fn (\PDO $pdo) => $work($pdo, $this->sandbox()->sanitizeSchemaName($schemaName)))
            : $this->executor()->withScratch($work);

        if ($part === 'TRIGGER') {
            try {
                $result = $onSandbox(fn (\PDO $pdo, string $schema) => $this->runTriggerOn($pdo, $schema, !$useTransaction,
                    $schemaSql, $seedData, $startFrom, $setupDdl, $setupDml, $prepareOnly ? '' : $answer, '', false, false));
            } catch (\Throwable $e) {
                SandboxFailure::rethrow($e);
                return ['status' => 'Error', 'part' => 'TRIGGER', 'message' => $e->getMessage(), 'executionTimeMs' => 0.0];
            }
            if (($result['status'] ?? '') === 'Error') {
                return $result;
            }
            if (!$prepareOnly && !empty($probes)) {
                $result['scenarios'] = $this->runTriggerScenarioPreview($schemaSql, $seedData, $startFrom, $setupDdl, $setupDml, $answer, $probes);
            }
            return $result;
        }

        $rowCounts = [];
        try {
            return $onSandbox(function (\PDO $pdo, string $schema) use ($part, $schemaSql, $seedData, $startFrom, $setupDdl, $setupDml, $answer, $prepareOnly, $cumulative, $useTransaction, &$rowCounts) {
            $rowCounts = [];
            if ($useTransaction) {
                $pdo->beginTransaction();
            }

            try {
                $knownTables = array_values(array_unique(array_merge(
                    $this->sandbox()->listTables($pdo, $schema),
                    $this->rewriter()->extractTableNames("{$schemaSql}\n{$setupDdl}\n{$setupDml}\n{$answer}")
                )));
                $rewrite = fn (string $sql) => $this->rewriter()->rewrite($sql, $schema, $knownTables);

                // Cộng dồn: schema sinh viên đã có bảng thì giữ nguyên và chạy tiếp; chỉ dựng trạng thái xuất phát khi trống.
                $needsBaseline = !$cumulative || empty($this->sandbox()->listTables($pdo, $schema));
                if ($needsBaseline) {
                    $this->sandbox()->cleanSchema($pdo, $schema);

                    if (in_array($startFrom, ['structure', 'provided'], true)) {
                        $this->executor()->executeSqlBatches($pdo, $rewrite($schemaSql));
                    }
                    if ($startFrom === 'provided') {
                        $this->executor()->executeSqlBatches($pdo, $rewrite($seedData));
                    }
                    if (trim($setupDdl) !== '') {
                        $this->executor()->executeSqlBatches($pdo, $rewrite($setupDdl));
                    }
                    if (trim($setupDml) !== '') {
                        $this->executor()->executeSqlBatches($pdo, $rewrite($setupDml));
                    }
                }

                [$startingSchemaTables] = $this->readWorkspaceSchema($pdo, $schema);
                $startingDataTables = $part === 'DML' ? $this->readWorkspaceTables($pdo, $startingSchemaTables, 1000, true, $schema) : [];

                $elapsedMs = 0.0;
                if (!$prepareOnly) {
                    $start = microtime(true);
                    $this->executor()->executeSqlBatchesCountingRows($pdo, $rewrite($answer), $rowCounts);
                    $elapsedMs = round((microtime(true) - $start) * 1000, 3);
                }

                [$afterSchemaTables, $flatColumns] = $this->readWorkspaceSchema($pdo, $schema);
                $afterDataTables = $this->readWorkspaceTables($pdo, $afterSchemaTables, 1000, true, $schema);

                $tables = $part === 'DDL' && !$prepareOnly && trim($answer) !== ''
                    ? [['name' => 'Table structure', 'columns' => ['Table', 'Column', 'Data type', 'Nullable'], 'rows' => $flatColumns]]
                    : $afterDataTables;

                $result = [
                    'status'          => 'Success',
                    'message'         => "{$part} executed successfully.",
                    'table'           => null,
                    'tables'          => $tables,
                    'schemaTables'    => $afterSchemaTables,
                    'schemaName'      => $schema,
                    'executionTimeMs' => $elapsedMs,
                    'rowCounts'       => $rowCounts,
                ];

                if (!$prepareOnly && $part === 'DDL') {
                    $result['schemaChanges'] = $this->computeSchemaChanges($startingSchemaTables, $afterSchemaTables);
                }
                if (!$prepareOnly && $part === 'DML') {
                    $result['dataChanges'] = $this->computeDataChanges($startingDataTables, $afterDataTables);
                }

                return $result;
            } catch (\Throwable $e) {
                SandboxFailure::rethrow($e);
                // Trên schema của sinh viên: trả kèm những gì đang có sau lỗi.
                if (!$cumulative) {
                    throw $e;
                }
                $errResult = [
                    'status'          => 'Error',
                    'message'         => $e->getMessage(),
                    'executionTimeMs' => 0,
                    'rowCounts'       => $rowCounts,
                ];
                try {
                    [$errSchemaTables] = $this->readWorkspaceSchema($pdo, $schema);
                    $errResult['schemaTables'] = $errSchemaTables;
                    $errResult['tables'] = $this->readWorkspaceTables($pdo, $errSchemaTables, 1000, false, $schema);
                } catch (\Throwable) {
                    // Ignore secondary read failure
                }

                return $errResult;
            } finally {
                if ($useTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
            });
        } catch (\Throwable $e) {
            SandboxFailure::rethrow($e);
            $errResult = [
                'status'          => 'Error',
                'message'         => $e->getMessage(),
                'executionTimeMs' => 0,
                'rowCounts'       => $rowCounts,
            ];
            // Giữ dạng trả về cũ của lượt chạy trên bản sao tạm: không còn bảng nào.
            if (!$useTransaction) {
                $errResult['schemaTables'] = [];
                $errResult['tables'] = [];
            }

            return $errResult;
        }
    }

    /**
     * Execute a single TRIGGER stage run on an already opened sandbox connection. Không `$persist` thì cả lượt chạy
     * nằm trong một giao dịch rồi hủy.
     */
    protected function runTriggerOn(
        \PDO $pdo,
        string $safeSchema,
        bool $persist,
        string $schemaSql,
        string $seedData,
        string $startFrom,
        string $setupDdl,
        string $setupDml,
        string $triggerSql,
        string $probeSql,
        bool $allTables,
        bool $cumulative
    ): array {
        $prepareOnly = trim($triggerSql) === '';
        $elapsedMs = 0.0;

        try {
            if (!$persist) {
                $pdo->beginTransaction();
            }

            try {
                $knownTables = array_values(array_unique(array_merge(
                    $this->sandbox()->listTables($pdo, $safeSchema),
                    $this->rewriter()->extractTableNames("{$schemaSql}\n{$setupDdl}\n{$setupDml}\n{$triggerSql}")
                )));
                $rewrite = fn (string $sql) => $this->rewriter()->rewrite($sql, $safeSchema, $knownTables);

                // Cộng dồn: giữ những gì sinh viên đã có, chỉ dựng trạng thái xuất phát khi schema còn trống.
                if (!$cumulative || empty($this->sandbox()->listTables($pdo, $safeSchema))) {
                    $this->sandbox()->cleanSchema($pdo, $safeSchema);

                    if ($startFrom !== 'empty') {
                        $this->executor()->executeSqlBatches($pdo, $rewrite($schemaSql));
                    }
                    if ($startFrom === 'provided') {
                        $this->executor()->executeSqlBatches($pdo, $rewrite($seedData));
                    }
                    if (trim($setupDdl) !== '') {
                        $this->executor()->executeSqlBatches($pdo, $rewrite($setupDdl));
                    }
                    if (trim($setupDml) !== '') {
                        $this->executor()->executeSqlBatches($pdo, $rewrite($setupDml));
                    }
                }

                [$beforeSchema] = $this->readWorkspaceSchema($pdo, $safeSchema);
                $triggers = [];

                if (!$prepareOnly) {
                    $start = microtime(true);
                    $this->executor()->executeSqlBatches($pdo, $rewrite($triggerSql));
                    $elapsedMs = round((microtime(true) - $start) * 1000, 3);

                    if (trim($probeSql) !== '') {
                        try {
                            $this->executor()->executeSqlBatches($pdo, $rewrite($probeSql));
                        } catch (\Throwable $e) {
                            SandboxFailure::rethrow($e);
                            // Trigger chặn thao tác (RAISERROR/THROW/ROLLBACK): đây là một kết quả hợp lệ của kịch bản,
                            // không phải lỗi chạy. Giao dịch ngoài có thể đã bị trigger hủy nên không đọc lại dữ liệu.
                            return [
                                'status'          => 'Success',
                                'part'            => 'TRIGGER',
                                'message'         => $e->getMessage(),
                                'blocked'         => true,
                                'schemaTables'    => $beforeSchema,
                                'schemaName'      => $safeSchema,
                                'tables'          => [],
                                'triggers'        => [],
                                'executionTimeMs' => $elapsedMs,
                            ];
                        }
                    }

                    $quotedSchema = $pdo->quote($safeSchema);
                    $trStmt = $pdo->query("
                        SELECT tr.name, t.name, tr.is_disabled, tr.is_instead_of_trigger
                        FROM sys.triggers tr
                        JOIN sys.tables t ON t.object_id = tr.parent_id
                        WHERE SCHEMA_NAME(t.schema_id) = {$quotedSchema} AND t.is_ms_shipped = 0
                        ORDER BY tr.name
                    ");
                    if ($trStmt) {
                        foreach ($trStmt->fetchAll(\PDO::FETCH_NUM) as [$trName, $tblName, $disabled, $insteadOf]) {
                            $triggers[] = [
                                'name'       => $trName,
                                'table'      => $tblName,
                                'isDisabled' => (bool) $disabled,
                                'insteadOf'  => (bool) $insteadOf,
                                'events'     => [],
                            ];
                        }
                    }

                    $evStmt = $pdo->query("
                        SELECT tr.name, te.type_desc
                        FROM sys.trigger_events te
                        JOIN sys.triggers tr ON tr.object_id = te.object_id
                        JOIN sys.tables t ON t.object_id = tr.parent_id
                        WHERE SCHEMA_NAME(t.schema_id) = {$quotedSchema} AND t.is_ms_shipped = 0
                    ");
                    $eventsMap = [];
                    if ($evStmt) {
                        foreach ($evStmt->fetchAll(\PDO::FETCH_NUM) as [$trName, $eventDesc]) {
                            $eventsMap[$trName][] = $eventDesc;
                        }
                    }
                    foreach ($triggers as &$trRow) {
                        $evs = $eventsMap[$trRow['name']] ?? [];
                        sort($evs);
                        $trRow['events'] = $evs;
                    }
                    unset($trRow);

                    if (empty($triggers)) {
                        throw new \RuntimeException('The SQL did not leave the requested trigger in the question database.');
                    }
                }

                $tables = $this->readWorkspaceTables($pdo, $beforeSchema, 100, false, $safeSchema);
                if (!$prepareOnly && !$allTables) {
                    $affected = array_map(fn ($r) => strtolower($r['table']), $triggers);
                    $tables = array_values(array_filter($tables, fn ($t) => in_array(strtolower($t['name']), $affected, true)));
                }

                return [
                    'status'          => 'Success',
                    'part'            => 'TRIGGER',
                    'message'         => $prepareOnly ? 'Starting database prepared.' : 'Trigger created successfully.',
                    'schemaTables'    => $beforeSchema,
                    'schemaName'      => $safeSchema,
                    'tables'          => $tables,
                    'triggers'        => $triggers,
                    'executionTimeMs' => $elapsedMs,
                ];
            } finally {
                if (!$persist && $pdo->inTransaction()) {
                    try {
                        $pdo->rollBack();
                    } catch (\Throwable) {
                    }
                }
            }
        } catch (\Throwable $e) {
            SandboxFailure::rethrow($e);
            return [
                'status'          => 'Error',
                'part'            => 'TRIGGER',
                'message'         => $e->getMessage(),
                'executionTimeMs' => $elapsedMs,
            ];
        }
    }

    /**
     * Fire each hidden scenario against the reference trigger so the teacher sees which tables it changes.
     */
    protected function runTriggerScenarioPreview(
        string $schemaSql,
        string $seedData,
        string $startFrom,
        string $setupDdl,
        string $setupDml,
        string $triggerSql,
        array $probes
    ): array {
        // Mỗi kịch bản chạy trên một schema tạm trống riêng.
        $runProbe = function (string $probe) use ($schemaSql, $seedData, $startFrom, $setupDdl, $setupDml, $triggerSql): array {
            try {
                return $this->executor()->withScratch(fn (\PDO $pdo, string $schema) => $this->runTriggerOn($pdo, $schema, false,
                    $schemaSql, $seedData, $startFrom, $setupDdl, $setupDml, $triggerSql, $probe, true, false));
            } catch (\Throwable $e) {
                SandboxFailure::rethrow($e);
                return ['status' => 'Error', 'message' => $e->getMessage()];
            }
        };

        $base = $runProbe('');
        $before = [];
        foreach ($base['tables'] ?? [] as $tbl) {
            $before[$tbl['name']] = $tbl['rows'];
        }

        $preview = [];
        foreach ($probes as $idx => $probe) {
            $scenarioNum = $idx + 1;
            $run = $runProbe((string) $probe);
            if (($run['status'] ?? '') !== 'Success') {
                $preview[] = [
                    'scenario'      => $scenarioNum,
                    'ok'            => false,
                    'message'       => $run['message'] ?? 'Scenario failed.',
                    'changedTables' => [],
                ];
                continue;
            }

            if (!empty($run['blocked'])) {
                $preview[] = [
                    'scenario'      => $scenarioNum,
                    'ok'            => true,
                    'blocked'       => true,
                    'changedTables' => [],
                    'dataHash'      => null,
                    'message'       => (string) ($run['message'] ?? ''),
                ];
                continue;
            }

            $changed = [];
            foreach ($run['tables'] ?? [] as $tbl) {
                $tName = $tbl['name'];
                if (($tbl['rows'] ?? []) != ($before[$tName] ?? null)) {
                    $changed[] = $tName;
                }
            }

            // Không bảng nào đổi nghĩa là trigger đã chặn thao tác (kể cả chặn êm, không báo lỗi).
            $preview[] = [
                'scenario'      => $scenarioNum,
                'ok'            => true,
                'blocked'       => empty($changed),
                'changedTables' => $changed,
                // So giá trị dữ liệu sau kịch bản (không chỉ tên bảng bị đổi).
                'dataHash'      => $this->dataFingerprint($run['tables'] ?? []),
                'message'       => '',
            ];
        }

        return $preview;
    }

    /**
     * Compare two result tables (columns and rows).
     */
    /**
     * So kết quả truy vấn. Tùy chọn (của câu SQL, xem sqlCompareOptions):
     * - checkRowOrder: so dòng theo đúng thứ tự (mặc định không tính thứ tự dòng);
     * - ignoreColumnNames: chỉ so số cột và giá trị theo vị trí, bỏ qua tên cột.
     * Giá trị số được so theo giá trị (10.50 = 10.5).
     */
    public function compareResults(array $actual, array $expected, array $options = []): array
    {
        $checkRowOrder = (bool) ($options['checkRowOrder'] ?? false);
        $ignoreColumnNames = (bool) ($options['ignoreColumnNames'] ?? false);
        $actCols = array_map(fn ($c) => strtolower((string) $c), $actual['columns'] ?? []);
        $expCols = array_map(fn ($c) => strtolower((string) $c), $expected['columns'] ?? []);

        if (count($actCols) !== count($expCols)) {
            return [false, 'Column count mismatch: returned ' . count($actCols) . ', expected ' . count($expCols) . '.'];
        }

        if (!$ignoreColumnNames && $actCols !== $expCols) {
            return [false, 'Column names or their order do not match the expected result.'];
        }

        $actRows = $actual['rows'] ?? [];
        $expRows = $expected['rows'] ?? [];

        if (count($actRows) !== count($expRows)) {
            return [false, 'Row count mismatch: returned ' . count($actRows) . ', expected ' . count($expRows) . '.'];
        }

        $normalize = function (array $rows) use ($checkRowOrder): array {
            $norm = array_map(function ($r) {
                return json_encode(array_map(fn ($v) => $this->normalizeCellValue($v), array_values((array) $r)));
            }, $rows);
            if (!$checkRowOrder) {
                sort($norm);
            }
            return $norm;
        };

        if ($normalize($actRows) !== $normalize($expRows)) {
            return [false, 'The result values or rows do not match the expected result.'];
        }

        return [true, 'Correct!'];
    }

    /** Giá trị ô để so: số được chuẩn hóa (bỏ số 0 thừa sau dấu thập phân), NULL giữ riêng. */
    private function normalizeCellValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        if (preg_match('/^-?\d+\.\d+$/', $text)) {
            $text = rtrim(rtrim($text, '0'), '.');
        }
        if ($text === '-0') {
            $text = '0';
        }

        return $text;
    }

    /**
     * Tùy chọn so kết quả của một câu SQL. `_checkRowOrder` = null nghĩa là tự động: tính thứ tự dòng khi
     * truy vấn đáp án có ORDER BY ở mức ngoài cùng.
     */
    public function sqlCompareOptions(?array $expectedPayload, string $referenceQuery): array
    {
        $payload = $expectedPayload ?? [];
        $rowOrder = $payload['_checkRowOrder'] ?? null;

        return [
            'checkRowOrder'     => is_bool($rowOrder) ? $rowOrder : $this->hasTopLevelOrderBy($referenceQuery),
            'ignoreColumnNames' => (bool) ($payload['_ignoreColumnNames'] ?? false),
        ];
    }

    /** Truy vấn có ORDER BY ở mức ngoài cùng (không tính trong ngoặc như OVER (ORDER BY ...) hay truy vấn con). */
    public function hasTopLevelOrderBy(string $sql): bool
    {
        $clean = preg_replace('~/\*.*?\*/~s', ' ', $sql) ?? $sql;
        $clean = preg_replace('/--[^\n]*/', ' ', $clean) ?? $clean;
        $clean = preg_replace("/'(?:[^']|'')*'/", "''", $clean) ?? $clean;
        $clean = preg_replace('/\[[^\]]*\]/', 'x', $clean) ?? $clean;

        $depth = 0;
        $flat = '';
        foreach (str_split($clean) as $ch) {
            if ($ch === '(') {
                $depth++;
                $flat .= ' ';
                continue;
            }
            if ($ch === ')') {
                $depth = max(0, $depth - 1);
                $flat .= ' ';
                continue;
            }
            $flat .= $depth === 0 ? $ch : ' ';
        }

        return (bool) preg_match('/\bORDER\s+BY\b/i', $flat);
    }

    /**
     * Run or submit a student DQL query on a problem.
     */
    /**
     * Chạy hoặc nộp một câu DQL.
     *
     * $data đến từ request của người dùng. Các tham số còn lại quyết định việc lưu bài, che điểm và schema chạy,
     * nên chỉ nơi gọi trong backend được đặt, không bao giờ đọc từ $data:
     * - $store: false khi chỉ cần kết quả chấm, nơi gọi tự lưu bài.
     * - $revealScore: bên chấm cần điểm thật kể cả khi hoạt động ẩn điểm.
     * - $questionOnly: nộp riêng một câu, không tính là nộp toàn bài.
     * - $schemaName: schema gốc để dựng bản sao tạm; null là schema của chính người dùng.
     */
    public function runOrSubmitDql(
        Problem $problem,
        array $data,
        User $user,
        bool $isSubmit = false,
        bool $store = true,
        bool $revealScore = false,
        bool $questionOnly = false,
        ?string $schemaName = null
    ): array {
        $query = (string) ($data['query'] ?? $data['script'] ?? '');
        $solutionId = $data['solutionId'] ?? $data['solution_id'] ?? $data['questionId'] ?? $data['question_id'] ?? null;
        $source = (string) ($data['source'] ?? 'Practice');
        $context = (string) ($data['context'] ?? 'Practice');
        $databaseType = (string) ($data['database'] ?? 'SQL Server');
        $solutions = $problem->sqlSolutions()->orderBy('order_index')->get();
        $enabledSolutions = $solutions->filter(fn ($s) => $s->enabled && trim($s->query) !== '')->values();
        $targetSolution = $solutionId
            ? $enabledSolutions->firstWhere('id', $solutionId)
            : $enabledSolutions->first();

        $testCases = $problem->testCases()->with('scripts')->orderBy('order_index')->get();
        $casesToRun = [];
        foreach ($testCases as $idx => $tc) {
            if (!$isSubmit && $tc->is_hidden) {
                continue;
            }
            $casesToRun[] = [$idx, $tc];
            if (!$isSubmit && count($casesToRun) === 1) {
                break;
            }
        }

        if (empty($casesToRun) && $testCases->isNotEmpty()) {
            $casesToRun[] = [0, $testCases->first()];
        }

        $setupSql = '';
        $expectedOutputs = [];
        $outputsVisible = true;
        if ($targetSolution && is_array($targetSolution->expected)) {
            $setupSql = (string) ($targetSolution->expected['_setupSql'] ?? '');
            $expectedOutputs = $targetSolution->expected['_expectedOutputs'] ?? [];
            $outputsVisible = ($targetSolution->expected['_expectedOutputVisible'] ?? true) !== false;
        } elseif (is_array($problem->expected)) {
            $expectedOutputs = $problem->expected['_expectedOutputs'] ?? [$problem->expected];
            $outputsVisible = ($problem->expected['_expectedOutputVisible'] ?? true) !== false;
        }

        $passed = 0;
        $total = max(1, count($casesToRun));
        $lastTable = null;
        $comparisons = [];
        $datasets = [];
        $firstError = null;
        $elapsedMs = 0.0;

        $schemaName = $schemaName
            ? $this->sandbox()->sanitizeSchemaName($schemaName)
            : $this->sandbox()->studentSchemaName($user->id, $context, $problem->id);

        try {
            // Truy vấn chạy trên bản sao tạm của CSDL tham chiếu (mỗi bộ dữ liệu một schema tạm, dọn ngay sau khi chạy);
            // không dùng và không đổi các bảng sinh viên tự tạo ở câu DDL.
            foreach ($casesToRun as [$datasetIndex, $tc]) {
                $script = $tc->scripts->first();
                $schemaSql = $script?->create_script ?? '';
                $seedSql = $script?->insert_script ?? '';
                $refQuery = $targetSolution ? $targetSolution->query : ($tc->expected_query ?? '');

                [$expected, $actual] = $this->executor()->withScratch(function (\PDO $pdo, string $workSchema) use ($schemaSql, $seedSql, $setupSql, $refQuery, $query, $expectedOutputs, $datasetIndex, $isSubmit) {
                    $asReference = function (\Closure $step) use ($isSubmit) {
                        try {
                            return $step();
                        } catch (\Throwable $e) {
                            SandboxFailure::rethrow($e);
                            throw $isSubmit ? new ReferenceSolutionException($e->getMessage(), $e) : $e;
                        }
                    };
                    $knownTables = $this->rewriter()->extractTableNames("{$schemaSql}\n{$setupSql}");
                    if (trim($schemaSql) !== '') {
                        foreach ([$schemaSql, $seedSql, $setupSql] as $setup) {
                            if (trim($setup) !== '') {
                                $asReference(fn () => $this->executor()->executeSqlBatches($pdo, $this->rewriter()->rewrite($setup, $workSchema, $knownTables)));
                            }
                        }
                        $knownTables = array_values(array_unique(array_merge(
                            $knownTables,
                            $this->sandbox()->listTables($pdo, $workSchema)
                        )));
                    }

                    $rewrittenRef = trim($refQuery) !== '' ? $this->rewriter()->rewrite($refQuery, $workSchema, $knownTables) : '';
                    $rewrittenStudent = $this->rewriter()->rewrite($query, $workSchema, $knownTables);

                    $pdo->beginTransaction();
                    try {
                        $expected = $expectedOutputs[$datasetIndex] ?? null;
                        if (!$expected && $rewrittenRef !== '') {
                            $expected = $asReference(fn () => $this->executor()->executeSelectQuery($pdo, $rewrittenRef, 10000));
                        }

                        return [$expected, $this->executor()->executeSelectQuery($pdo, $rewrittenStudent, 10000)];
                    } finally {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                    }
                });

                $elapsedMs += $actual['executionTimeMs'] ?? 0;
                $publicActual = [
                    'name'     => $actual['name'] ?? 'Result',
                    'columns'  => $actual['columns'] ?? [],
                    'rows'     => array_slice($actual['rows'] ?? [], 0, 100),
                    'rowCount' => count($actual['rows'] ?? []),
                ];

                if (!$tc->is_hidden) {
                    $lastTable = $publicActual;
                }

                if ($expected) {
                    [$correct, $msg] = $this->compareResults($actual, $expected, $this->sqlCompareOptions(
                        is_array($targetSolution?->expected) ? $targetSolution->expected : null,
                        (string) $refQuery
                    ));
                    $publicExpected = [
                        'name'     => $expected['name'] ?? 'Result',
                        'columns'  => $expected['columns'] ?? [],
                        'rows'     => array_slice($expected['rows'] ?? [], 0, 100),
                        'rowCount' => count($expected['rows'] ?? []),
                    ];
                    if (!$tc->is_hidden && $outputsVisible) {
                        $comparisons[] = [
                            'dataset'       => $datasetIndex + 1,
                            'actualTable'   => $publicActual,
                            'expectedTable' => $publicExpected,
                            'matched'       => $correct,
                        ];
                    }
                    if ($correct) {
                        $passed++;
                    } elseif ($firstError === null) {
                        $firstError = $isSubmit
                            ? 'Dataset ' . ($datasetIndex + 1) . ': ' . $msg
                            : 'The query ran successfully, but its output differs from the expected result.';
                    }
                    $datasets[] = [
                        'dataset'      => $datasetIndex + 1,
                        'correct'      => $correct,
                        'runtimeError' => false,
                        'message'      => $correct ? 'Matched' : $msg,
                    ];
                } else {
                    $passed++;
                    $datasets[] = [
                        'dataset'      => $datasetIndex + 1,
                        'correct'      => true,
                        'runtimeError' => false,
                        'message'      => 'The query ran successfully.',
                    ];
                }
            }

            if (!$isSubmit) {
                return [
                    'status'          => 'Tabular result',
                    'message'         => $firstError ?? 'The query ran successfully.',
                    'table'           => $lastTable,
                    'passed'          => $passed,
                    'total'           => $total,
                    'executionTimeMs' => round($elapsedMs, 3),
                    'comparisons'     => $comparisons,
                ];
            }

            $status = $passed === $total ? 'Accepted' : ($passed > 0 ? 'Partial' : 'Wrong Answer');
            $score = $status === 'Accepted' ? 100 : ($status === 'Partial' ? (int) round(($passed / $total) * 100) : 0);

            $section = [
                'part'            => 'SQL',
                'status'          => $status,
                'message'         => $status === 'Accepted' ? 'Congratulations! Your solution passed all test cases.' : ($firstError ?? 'Wrong Answer'),
                'passed'          => $passed,
                'total'           => $total,
                'executionTimeMs' => round($elapsedMs, 3),
                'comparisons'     => $comparisons,
                'table'           => $lastTable,
            ];
            if ($questionOnly) {
                $section['questionId'] = $solutionId;
                $section['_questionSubmission'] = [
                    'part'       => 'SQL',
                    'questionId' => $solutionId,
                    'score'      => $score,
                ];
            }

            $subId = null;
            if ($store) {
                $subId = (string) Str::uuid();
                Submission::create([
                    'id'            => $subId,
                    'user_id'       => $user->id,
                    'problem_id'    => $problem->id,
                    'source'        => $source,
                    'context'       => $context,
                    'result'        => $status,
                    'score'         => $score,
                    'query_text'    => $query,
                    'database_type' => $databaseType,
                    'schema_name'   => $schemaName,
                    'submitted_at'  => now(),
                ]);

                WorkspaceSubmissionResult::updateOrCreate(
                    ['submission_id' => $subId],
                    ['sections' => [$section]]
                );
            }

            $activity = (in_array($source, ['Assignments', 'ExamSession', 'Assignment'], true) && $context && $context !== 'Practice')
                ? Assignment::find($context)
                : null;
            // $revealScore: bên chấm (ActivityAttemptGradingService) cần kết quả thật để tính điểm; việc che điểm
            // với sinh viên do bên gọi/bên đọc lo. Không có nó thì ca thi ẩn điểm sẽ luôn bị chấm 0.
            $scoreVisible = $revealScore || !$activity || (bool) $activity->show_scores_after_submit;
            // Nộp từng câu trong kỳ thi: đúng/sai và bảng so sánh luôn hiện, điểm số vẫn theo "Hiện điểm sau khi nộp".
            $resultVisible = $scoreVisible || ($questionOnly && $this->isExamActivity($activity));

            return [
                'id'              => $subId,
                'questionId'      => $questionOnly ? $solutionId : null,
                'questionOnly'    => $questionOnly,
                'status'          => $resultVisible ? $status : 'Submitted',
                'message'         => $resultVisible ? $section['message'] : 'Your submission has been saved. Scores are hidden by your instructor.',
                'table'           => $resultVisible ? $lastTable : null,
                'passed'          => $resultVisible ? $passed : 0,
                'total'           => $total,
                'score'           => $scoreVisible ? $score : null,
                'maxScore'        => 100,
                'scoreVisible'    => $scoreVisible,
                'executionTimeMs' => round($elapsedMs, 3),
                'comparisons'     => $resultVisible ? $comparisons : [],
                'datasets'        => $resultVisible ? $datasets : [],
                'sections'        => $resultVisible ? [$this->publicQuestionSection($section, $scoreVisible)] : [],
            ];
        } catch (\Throwable $e) {
            SandboxFailure::rethrow($e);
            return [
                'status'  => 'Runtime Error',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Bảng "Kết quả mong đợi" của một câu DQL cho sinh viên xem trong mô tả câu hỏi.
     *
     * Chỉ các bộ dữ liệu không ẩn. Bảng đã lưu sẵn (`_expectedOutputs`) thì dùng luôn; chưa có thì chạy đáp án của giảng
     * viên trên bản sao tạm của bộ dữ liệu rồi nhớ kết quả (cache theo nội dung đáp án + dữ liệu, nên sửa đáp án là tự tính lại).
     * Giảng viên tắt "hiện kết quả mong đợi" thì trả visible = false.
     *
     * @return array{visible: bool, samples: list<array{dataset: int, table: array}>}
     */
    public function expectedOutputSamples(Problem $problem, string $questionId): array
    {
        $solutions = $problem->sqlSolutions()->orderBy('order_index')->get()
            ->filter(fn ($s) => $s->enabled && trim((string) $s->query) !== '')->values();
        $target = $questionId !== '' ? $solutions->firstWhere('id', $questionId) : $solutions->first();
        $meta = $target && is_array($target->expected) ? $target->expected : [];

        if (($meta['_expectedOutputVisible'] ?? true) === false) {
            return ['visible' => false, 'samples' => []];
        }

        $stored = is_array($meta['_expectedOutputs'] ?? null) ? $meta['_expectedOutputs'] : [];
        $setupSql = (string) ($meta['_setupSql'] ?? '');
        $samples = [];

        foreach ($problem->testCases()->with('scripts')->orderBy('order_index')->get() as $idx => $tc) {
            if ($tc->is_hidden) {
                continue;
            }
            $table = $stored[$idx] ?? null;
            if (!$table) {
                $refQuery = $target ? (string) $target->query : (string) ($tc->expected_query ?? '');
                if (trim($refQuery) === '') {
                    continue;
                }
                $script = $tc->scripts->first();
                $table = $this->referenceOutput($refQuery, (string) ($script?->create_script ?? ''), (string) ($script?->insert_script ?? ''), $setupSql);
            }
            if (!$table) {
                continue;
            }
            $samples[] = [
                'dataset' => $idx + 1,
                'table'   => [
                    'name'     => $table['name'] ?? 'Result',
                    'columns'  => $table['columns'] ?? [],
                    'rows'     => array_slice($table['rows'] ?? [], 0, 100),
                    'rowCount' => count($table['rows'] ?? []),
                ],
            ];
        }

        return ['visible' => true, 'samples' => $samples];
    }

    /** Chạy đáp án trên bản sao tạm của một bộ dữ liệu; null khi lỗi (không cache lỗi). */
    protected function referenceOutput(string $refQuery, string $schemaSql, string $seedSql, string $setupSql): ?array
    {
        $key = 'dql-expected:' . sha1(json_encode([$refQuery, $schemaSql, $seedSql, $setupSql]));

        return Cache::remember($key, now()->addDay(), function () use ($refQuery, $schemaSql, $seedSql, $setupSql, $key) {
            try {
                return $this->executor()->withScratch(function (\PDO $pdo, string $schema) use ($refQuery, $schemaSql, $seedSql, $setupSql) {
                    $known = $this->rewriter()->extractTableNames("{$schemaSql}\n{$setupSql}");
                    foreach ([$schemaSql, $seedSql, $setupSql] as $script) {
                        if (trim($script) !== '') {
                            $this->executor()->executeSqlBatches($pdo, $this->rewriter()->rewrite($script, $schema, $known));
                        }
                    }
                    $known = array_values(array_unique(array_merge($known, $this->sandbox()->listTables($pdo, $schema))));

                    $pdo->beginTransaction();
                    try {
                        return $this->executor()->executeSelectQuery($pdo, $this->rewriter()->rewrite($refQuery, $schema, $known), 10000);
                    } finally {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                    }
                });
            } catch (\Throwable) {
                return null;
            }
        });
    }

    /**
     * Làm lại từ đầu: xóa mọi bảng/ràng buộc/trigger trong schema riêng của sinh viên cho bài này.
     * Lần chạy kế tiếp sẽ dựng lại trạng thái xuất phát của câu hỏi đang làm.
     */
    public function resetStudentDatabase(Problem $problem, array $data, User $user): array
    {
        $context = (string) ($data['context'] ?? 'Practice');
        $schema = $this->sandbox()->studentSchemaName($user->id, $context, $problem->id);
        $empty = ['schemaName' => $schema, 'schemaTables' => [], 'tables' => []];

        try {
            SandboxLock::run(function () use ($schema) {
                /** @var \PDO $pdo */
                $pdo = DB::connection('sqlsrv')->getPdo();
                if ($this->sandbox()->schemaExists($pdo, $schema)) {
                    $this->sandbox()->cleanSchema($pdo, $schema);
                }
            });

            return ['status' => 'Success'] + $empty;
        } catch (\Throwable $e) {
            SandboxFailure::rethrow($e);
            return ['status' => 'Error', 'message' => $e->getMessage()] + $empty;
        }
    }

    /**
     * Cấu trúc và dữ liệu đang có trong schema riêng của sinh viên cho bài này (đọc lại tại thời điểm gọi).
     * Chỉ đọc: không tạo schema, không chạy script. Chưa có schema hoặc chưa có bảng thì trả danh sách rỗng.
     *
     * @return array{status: string, schemaName: string, schemaTables: array, tables: array}
     */
    public function readStudentDatabase(Problem $problem, array $data, User $user): array
    {
        $context = (string) ($data['context'] ?? 'Practice');
        $schema = $this->sandbox()->studentSchemaName($user->id, $context, $problem->id);
        $empty = ['status' => 'Success', 'schemaName' => $schema, 'schemaTables' => [], 'tables' => []];

        try {
            if (!SandboxLock::run(fn () => $this->sandbox()->schemaExists(DB::connection('sqlsrv')->getPdo(), $schema))) {
                return $empty;
            }

            // Đọc dưới quyền của chính schema đó: cột tính toán trong bảng của sinh viên có thể gọi hàm do họ viết.
            return $this->executor()->withSchema($schema, function (\PDO $pdo) use ($schema) {
                [$schemaTables] = $this->readWorkspaceSchema($pdo, $schema);

                return [
                    'status'       => 'Success',
                    'schemaName'   => $schema,
                    'schemaTables' => $schemaTables,
                    'tables'       => $this->readWorkspaceTables($pdo, $schemaTables, 1000, false, $schema),
                ];
            });
        } catch (\Throwable $e) {
            SandboxFailure::rethrow($e);
            return ['status' => 'Error', 'message' => $e->getMessage()] + $empty;
        }
    }

    /**
     * Run workspace section (DDL / DML / SQL / TRIGGER) or prepare question database.
     */
    public function runProblemWorkspace(Problem $problem, array $data, User $user, bool $prepareOnly = false): array
    {
        $part = strtoupper((string) ($data['part'] ?? 'SQL'));
        $solutionId = $data['solutionId'] ?? $data['solution_id'] ?? $data['questionId'] ?? $data['question_id'] ?? null;
        $context = (string) ($data['context'] ?? 'Practice');
        $schemaName = $this->sandbox()->studentSchemaName($user->id, $context, $problem->id);

        $tc = $problem->testCases()->with('scripts')->orderBy('order_index')->where('is_hidden', false)->first()
            ?? $problem->testCases()->with('scripts')->orderBy('order_index')->first();
        $script = $tc?->scripts->first();
        $schemaSql = $script?->create_script ?? '';
        $seedSql = $script?->insert_script ?? '';

        if ($part === 'SQL') {
            $solutions = $problem->sqlSolutions()->orderBy('order_index')->get();
            $target = $solutionId ? $solutions->firstWhere('id', $solutionId) : $solutions->first();
            $setupSql = is_array($target?->expected) ? (string) ($target->expected['_setupSql'] ?? '') : '';
            $result = $this->validateSolution([
                'schema'            => $schemaSql,
                'seedData'          => $seedSql,
                'setupSql'          => $setupSql,
                'prepareOnly'       => $prepareOnly,
                'referenceSolution' => (string) ($data['query'] ?? ''),
            ]);
            if ($target) {
                $result['questionId'] = $target->id;
            }
            return $result;
        }

        $exerciseRow = ProblemStageExercise::where('problem_id', $problem->id)->where('part', $part)->first();
        $questions = $exerciseRow && is_array($exerciseRow->config) ? ($exerciseRow->config['questions'] ?? []) : [];
        $stageQuestion = null;
        if (!empty($questions)) {
            foreach ($questions as $q) {
                if ($solutionId && ($q['id'] ?? null) === $solutionId) {
                    $stageQuestion = $q;
                    break;
                }
            }
            if (!$stageQuestion) {
                $stageQuestion = $questions[0];
            }
        }

        $answerScript = $part === 'DDL'
            ? (string) ($data['ddl'] ?? $data['script'] ?? '')
            : ($part === 'DML' ? (string) ($data['dml'] ?? $data['script'] ?? '') : (string) ($data['trigger'] ?? $data['script'] ?? ''));

        $result = $this->validateStage([
            'part'        => $part,
            'schema'      => $schemaSql,
            'seedData'    => $seedSql,
            'prepareOnly' => $prepareOnly,
            'question'    => [
                'id'        => $stageQuestion['id'] ?? 'q1',
                'answer'    => $answerScript,
                'startFrom' => $stageQuestion['startFrom'] ?? $stageQuestion['start_from'] ?? ($part === 'DDL' ? 'empty' : 'provided'),
                'setupDdl'  => $stageQuestion['setupDdl'] ?? $stageQuestion['setup_ddl'] ?? '',
                'setupDml'  => $stageQuestion['setupDml'] ?? $stageQuestion['setup_dml'] ?? '',
                'probes'    => [],
            ],
        ], $schemaName, persist: true);

        if ($stageQuestion && isset($stageQuestion['id'])) {
            $result['questionId'] = $stageQuestion['id'];
        }

        return $result;
    }

    protected function isExamActivity(?Assignment $activity): bool
    {
        return $activity !== null && (bool) ($activity->examination_id || $activity->exam_mode);
    }

    /** Sinh viên chỉ nộp kiểm tra được câu thuộc đề (mã đề) của mình, và chỉ khi chưa nộp toàn bài. */
    protected function assertQuestionInStudentExam(Assignment $activity, Problem $problem, string $part, string $questionId, User $user): void
    {
        if (\App\Models\ActivityAttempt::where('assignment_id', $activity->id)->where('user_id', $user->id)->where('status', 'submitted')->exists()) {
            abort(403, 'Bài thi đã được nộp.');
        }
        if ($questionId === '') {
            return;
        }
        $member = AssignmentProblem::where('assignment_id', $activity->id)->where('problem_id', $problem->id)->first();
        $selection = app(ExaminationService::class)->studentSelectionForProblem($user, $activity, $member);
        if (is_array($selection) && isset($selection[$part]['questionIds']) && !in_array($questionId, $selection[$part]['questionIds'], true)) {
            abort(403, 'Câu hỏi này không thuộc đề của bạn.');
        }
    }

    /** Bản kết quả từng câu gửi cho sinh viên: bỏ điểm ghi kèm khi kỳ thi ẩn điểm. */
    protected function publicQuestionSection(array $section, bool $scoreVisible): array
    {
        if (!$scoreVisible) {
            unset($section['_questionSubmission']);
        }

        return $section;
    }

    public function assertActivitySubmissionWindow(?Assignment $activity, User $user): void
    {
        if (!$activity) {
            return;
        }
        $isStudent = !app(StaffAccess::class)->isStaff($user);
        if (!$isStudent) {
            return;
        }
        if ($activity->opens && now()->lessThan($activity->opens)) {
            abort(403, 'Bài tập này chưa mở để nộp bài.');
        }
        if ($activity->closes && now()->greaterThan($activity->closes)) {
            abort(403, 'Đã quá hạn nộp bài.');
        }
    }

    /**
     * Luật của một lần nộp bài chính thức (cả bài toán) vào bài tập hoặc ca thi: sinh viên đang thi phải dùng
     * "Nộp và thoát", còn trong hạn và còn lượt nộp. Lần nộp từng câu không tính vào số lượt.
     *
     * @return int số lần đã nộp chính thức trước lần này
     */
    public function assertOfficialSubmissionAllowed(Problem $problem, Assignment $activity, User $user): int
    {
        if ($this->isExamActivity($activity) && !app(StaffAccess::class)->isStaff($user)) {
            abort(403, 'Use Submit & Exit to submit the complete exam.');
        }
        $this->assertActivitySubmissionWindow($activity, $user);

        $officialCount = Submission::where('user_id', $user->id)
            ->where('context', $activity->id)
            ->where('problem_id', $problem->id)
            ->whereIn('source', ['Assignments', 'ExamSession', 'Assignment'])
            ->whereDoesntHave('workspaceResult', function ($q) {
                $q->whereRaw("JSON_EXTRACT(sections, '$[0]._questionSubmission.part') IS NOT NULL");
            })
            ->count();

        if ($activity->max_submissions !== null && $officialCount >= (int) $activity->max_submissions) {
            abort(403, 'You have reached the submission limit for this problem.');
        }

        return $officialCount;
    }

    public function resolveSqlSolutionsForGrading(Problem $problem, ?array $selection = null): \Illuminate\Support\Collection
    {
        $sols = $problem->sqlSolutions->sortBy('order_index')
            ->filter(fn ($s) => $s->enabled && trim((string) $s->query) !== '')
            ->values();

        if ($sols->isEmpty()) {
            $tc = $problem->testCases->sortBy('order_index')->first();
            $legacyQuery = trim((string) ($tc?->expected_query ?? ''));
            if ($legacyQuery !== '') {
                $sols = collect([(object) [
                    'id'          => '__base_sql__',
                    'description' => '',
                    'query'       => $legacyQuery,
                    'expected'    => is_array($problem->expected) ? $problem->expected : null,
                ]]);
            }
        }

        if (is_array($selection) && isset($selection['SQL']['questionIds'])) {
            $allowed = array_flip($selection['SQL']['questionIds']);
            $sols = $sols->filter(fn ($s) => isset($allowed[$s->id]))->values();
        }

        return $sols;
    }

    public function resolveStageQuestionsForGrading(
        Problem $problem,
        string $part,
        string $schemaSql,
        string $seedSql,
        ?array $selection = null
    ): array {
        $part = strtoupper($part);
        $exRow = $problem->relationLoaded('stageExercises')
            ? $problem->stageExercises->firstWhere('part', $part)
            : ProblemStageExercise::where('problem_id', $problem->id)->where('part', $part)->first();
        $questions = $exRow && is_array($exRow->config) ? ($exRow->config['questions'] ?? []) : [];

        $selectedIds = (is_array($selection) && isset($selection[$part]['questionIds']))
            ? $selection[$part]['questionIds']
            : null;

        if ($part === 'DDL' && trim($schemaSql) !== '' && (empty($questions) || (is_array($selectedIds) && in_array('__base_ddl__', $selectedIds, true)))) {
            array_unshift($questions, [
                'id'        => '__base_ddl__',
                'name'      => 'create_tables.sql',
                'answer'    => $schemaSql,
                'startFrom' => 'empty',
                'setupDdl'  => '',
                'setupDml'  => '',
                'probes'    => [],
            ]);
        }

        if ($part === 'DML' && trim($schemaSql) !== '' && trim($seedSql) !== '' && (empty($questions) || (is_array($selectedIds) && in_array('__base_dml__', $selectedIds, true)))) {
            array_unshift($questions, [
                'id'        => '__base_dml__',
                'answer'    => $seedSql,
                'startFrom' => 'structure',
                'setupDdl'  => '',
                'setupDml'  => '',
                'probes'    => [],
            ]);
        }

        if (is_array($selectedIds)) {
            $allowed = array_flip($selectedIds);
            $questions = array_values(array_filter($questions, fn ($q) => isset($allowed[$q['id'] ?? ''])));
        }

        return $questions;
    }

    /**
     * Submit an individual workspace question (POST /api/problems/{id}/workspace/questions/submit)
     * or full workspace (POST /api/problems/{id}/workspace/submit).
     */
    public function submitProblemWorkspaceQuestion(Problem $problem, array $data, User $user): array
    {
        $part = strtoupper((string) ($data['part'] ?? 'SQL'));
        $source = (string) ($data['source'] ?? 'Practice');
        $context = (string) ($data['context'] ?? 'Practice');

        $activity = (in_array($source, ['Assignments', 'ExamSession', 'Assignment'], true) && $context && $context !== 'Practice')
            ? Assignment::find($context)
            : null;
        // Trong kỳ thi sinh viên được nộp từng câu để biết đúng/sai; lần nộp này chỉ lưu kết quả của câu, không phải nộp
        // toàn bài (xem ActivityAttemptGradingService::applyBestQuestionSubmissions), nên không tính vào số lượt nộp.
        $this->assertActivitySubmissionWindow($activity, $user);
        if ($this->isExamActivity($activity) && !app(StaffAccess::class)->isStaff($user)) {
            $this->assertQuestionInStudentExam($activity, $problem, $part, (string) ($data['solutionId'] ?? $data['solution_id'] ?? $data['questionId'] ?? $data['question_id'] ?? ''), $user);
        }

        if ($activity && $activity->max_submissions !== null) {
            $officialCount = Submission::where('user_id', $user->id)
                ->where('context', $activity->id)
                ->where('problem_id', $problem->id)
                ->whereIn('source', ['Assignments', 'ExamSession', 'Assignment'])
                ->whereDoesntHave('workspaceResult', function ($q) {
                    $q->whereRaw("JSON_EXTRACT(sections, '$[0]._questionSubmission.part') IS NOT NULL");
                })
                ->count();
            if ($officialCount >= (int) $activity->max_submissions) {
                abort(403, 'You have reached the submission limit for this problem.');
            }
        }

        if ($part === 'SQL') {
            return $this->runOrSubmitDql($problem, $data, $user, true, questionOnly: true);
        }

        $solutionId = $data['solutionId'] ?? $data['solution_id'] ?? $data['questionId'] ?? $data['question_id'] ?? null;
        $databaseType = (string) ($data['database'] ?? 'SQL Server');

        $tc = $problem->testCases()->with('scripts')->orderBy('order_index')->where('is_hidden', false)->first()
            ?? $problem->testCases()->with('scripts')->orderBy('order_index')->first();
        $script = $tc?->scripts->first();
        $schemaSql = $script?->create_script ?? '';
        $seedSql = $script?->insert_script ?? '';

        $stageQuestion = null;
        if ($solutionId === '__base_ddl__' || $solutionId === '__base_dml__') {
            $resolvedBase = $this->resolveStageQuestionsForGrading($problem, $part, $schemaSql, $seedSql, [$part => ['questionIds' => [$solutionId]]]);
            $stageQuestion = $resolvedBase[0] ?? null;
        }
        if (!$stageQuestion) {
            $exerciseRow = ProblemStageExercise::where('problem_id', $problem->id)->where('part', $part)->first();
            $questions = $exerciseRow && is_array($exerciseRow->config) ? ($exerciseRow->config['questions'] ?? []) : [];
            foreach ($questions as $q) {
                if ($solutionId && ($q['id'] ?? null) === $solutionId) {
                    $stageQuestion = $q;
                    break;
                }
            }
            if (!$stageQuestion && !empty($questions)) {
                $stageQuestion = $questions[0];
            }
        }

        $studentScript = (string) ($data['script'] ?? ($part === 'DDL'
            ? ($data['ddl'] ?? $data['query'] ?? '')
            : ($part === 'DML' ? ($data['dml'] ?? $data['query'] ?? '') : ($data['trigger'] ?? $data['query'] ?? ''))));

        $expectedAnswer = $stageQuestion['answer'] ?? ($part === 'DDL' ? $schemaSql : ($part === 'DML' ? $seedSql : ''));
        $startFrom = $stageQuestion['startFrom'] ?? $stageQuestion['start_from'] ?? ($part === 'DDL' ? 'empty' : 'provided');
        $setupDdl = $stageQuestion['setupDdl'] ?? $stageQuestion['setup_ddl'] ?? '';
        $setupDml = $stageQuestion['setupDml'] ?? $stageQuestion['setup_dml'] ?? '';
        $probes = is_array($stageQuestion['probes'] ?? null) ? $stageQuestion['probes'] : [];

        $schemaName = $this->sandbox()->studentSchemaName($user->id, $context, $problem->id);

        $actualRun = $this->validateStage([
            'part'        => $part,
            'schema'      => $schemaSql,
            'seedData'    => $seedSql,
            'prepareOnly' => false,
            'question'    => [
                'id'        => $stageQuestion['id'] ?? 'q1',
                'answer'    => $studentScript,
                'startFrom' => $startFrom,
                'setupDdl'  => $setupDdl,
                'setupDml'  => $setupDml,
                'probes'    => $probes,
            ],
        ], $schemaName, persist: true, isolated: true);

        if (($actualRun['status'] ?? '') === 'Error') {
            $status = 'Runtime Error';
            $passed = 0;
            $total = 1;
            $msg = $actualRun['message'] ?? 'Runtime Error';
        } else {
            $expectedRun = $this->referenceStageRun([
                'part'        => $part,
                'schema'      => $schemaSql,
                'seedData'    => $seedSql,
                'prepareOnly' => false,
                'question'    => [
                    'id'        => $stageQuestion['id'] ?? 'q1',
                    'answer'    => $expectedAnswer,
                    'startFrom' => $startFrom,
                    'setupDdl'  => $setupDdl,
                    'setupDml'  => $setupDml,
                    'probes'    => $probes,
                ],
            ]);

            if ($part === 'DDL') {
                $matched = $this->schemasMatch($actualRun['schemaTables'] ?? [], $expectedRun['schemaTables'] ?? [], !empty($stageQuestion['checkColumnOrder']));
            } elseif ($part === 'DML') {
                $matched = $this->dataMatchesExpected($expectedRun['tables'] ?? [], $actualRun['tables'] ?? []);
            } else {
                $matched = $this->triggerMatchesExpected($actualRun, $expectedRun, $probes);
            }

            $status = $matched ? 'Accepted' : 'Wrong Answer';
            $passed = $matched ? 1 : 0;
            $total = 1;
            $msg = $matched ? "{$part} passed all checks." : "{$part} result differs from the expected database state.";
        }

        $score = $status === 'Accepted' ? 100 : 0;
        $qid = $stageQuestion['id'] ?? $solutionId;
        $subId = (string) Str::uuid();
        Submission::create([
            'id'            => $subId,
            'user_id'       => $user->id,
            'problem_id'    => $problem->id,
            'source'        => $source,
            'context'       => $context,
            'result'        => $status,
            'score'         => $score,
            'query_text'    => $studentScript,
            'database_type' => $databaseType,
            'schema_name'   => $schemaName,
            'submitted_at'  => now(),
        ]);

        $section = [
            'part'                => $part,
            'questionId'          => $qid,
            'status'              => $status,
            'message'             => $msg,
            'passed'              => $passed,
            'total'               => $total,
            'executionTimeMs'     => $actualRun['executionTimeMs'] ?? 0,
            'tables'              => $actualRun['tables'] ?? [],
            'schemaTables'        => $actualRun['schemaTables'] ?? [],
            '_questionSubmission' => [
                'part'       => $part,
                'questionId' => $qid,
                'score'      => $score,
            ],
        ];

        WorkspaceSubmissionResult::updateOrCreate(
            ['submission_id' => $subId],
            ['sections' => [$section]]
        );

        $scoreVisible = !$activity || (bool) $activity->show_scores_after_submit;
        // Trong kỳ thi, đúng/sai của câu luôn hiện (đó là mục đích nộp từng câu); chỉ điểm số phụ thuộc "Hiện điểm sau khi nộp".
        $resultVisible = $scoreVisible || $this->isExamActivity($activity);

        return [
            'id'              => $subId,
            'questionId'      => $qid,
            'questionOnly'    => true,
            'status'          => $resultVisible ? $status : 'Submitted',
            'message'         => $resultVisible ? $msg : 'Your submission has been saved. Scores are hidden by your instructor.',
            'passed'          => $resultVisible ? $passed : 0,
            'total'           => $total,
            'score'           => $scoreVisible ? $score : null,
            'maxScore'        => 100,
            'scoreVisible'    => $scoreVisible,
            'executionTimeMs' => $actualRun['executionTimeMs'] ?? 0,
            'sections'        => $resultVisible ? [$this->publicQuestionSection($section, $scoreVisible)] : [],
        ];
    }

    /**
     * Submit complete multi-part workspace (DDL / DML / SQL / TRIGGER) and store official submission.
     */
    public function submitProblemWorkspace(Problem $problem, array $data, User $user): array
    {
        $source = (string) ($data['source'] ?? 'Practice');
        $context = (string) ($data['context'] ?? 'Practice');
        $databaseType = (string) ($data['database'] ?? 'SQL Server');
        $schemaName = $this->sandbox()->studentSchemaName($user->id, $context, $problem->id);

        $isActivity = in_array($source, ['Assignments', 'ExamSession', 'Assignment'], true)
            && $context !== '' && $context !== 'Practice';

        $activity = $isActivity ? Assignment::find($context) : null;
        $member = $activity
            ? AssignmentProblem::where('assignment_id', $activity->id)->where('problem_id', $problem->id)->first()
            : null;

        $maximum = $member ? (float) $member->points : 100.0;
        $used = $activity ? $this->assertOfficialSubmissionAllowed($problem, $activity, $user) + 1 : null;

        $parts = ($member && is_array($member->workspace_parts))
            ? $member->workspace_parts
            : ($problem->workspace_parts ?: ['SQL']);

        $selection = ($activity && $member)
            ? app(ExaminationService::class)->studentSelectionForProblem($user, $activity, $member)
            : null;

        $problem->loadMissing(['testCases.scripts', 'sqlSolutions', 'stageExercises']);

        $tc = $problem->testCases->sortBy('order_index')->where('is_hidden', false)->first()
            ?? $problem->testCases->sortBy('order_index')->first();
        $script = $tc?->scripts->first();
        $schemaSql = $script?->create_script ?? '';
        $seedSql = $script?->insert_script ?? '';

        $rawScripts = [
            'DDL'     => (string) ($data['ddl'] ?? ''),
            'DML'     => (string) ($data['dml'] ?? ''),
            'SQL'     => (string) ($data['query'] ?? ''),
            'TRIGGER' => (string) ($data['trigger'] ?? ''),
        ];

        $sections = [];
        $totalQuestions = 0;
        $passedQuestions = 0;
        $formattedParts = [];

        foreach ($parts as $part) {
            $part = strtoupper((string) $part);
            $rawPartScript = $rawScripts[$part] ?? '';
            $formattedParts[] = "-- {$part}\n{$rawPartScript}";

            if ($part === 'SQL') {
                $sols = $this->resolveSqlSolutionsForGrading($problem, $selection);

                $solIds = $sols->pluck('id')->all();
                $extractedSql = $this->extractQuestionScripts($rawPartScript, $solIds);

                $qResults = [];
                $partPassed = 0;
                $partTotal = max(1, $sols->count());

                foreach ($sols as $sol) {
                    $studentSql = trim((string) ($extractedSql[$sol->id] ?? ''));
                    $totalQuestions++;

                    if ($studentSql === '') {
                        $qResults[] = [
                            'id'          => $sol->id,
                            'description' => $sol->description ?? '',
                            'status'      => 'Not Answered',
                            'message'     => 'No query submitted for this question.',
                            'passed'      => 0,
                            'total'       => 1,
                            'ratio'       => 0.0,
                            'datasets'    => [],
                            'query'       => '',
                        ];
                        continue;
                    }

                    $run = $this->runOrSubmitDql($problem, [
                        'query'      => $studentSql,
                        'solutionId' => $sol->id,
                        'source'     => $source,
                        'context'    => $context,
                    ], $user, true, store: false);

                    $qPassed = (int) ($run['passed'] ?? 0);
                    $qTotal = max(1, (int) ($run['total'] ?? 1));
                    $matched = ($run['status'] ?? '') === 'Accepted'
                        && $qPassed === $qTotal
                        && ($run['total'] ?? 0) > 0;
                    if ($matched) {
                        $partPassed++;
                        $passedQuestions++;
                    }

                    $qResults[] = [
                        'id'              => $sol->id,
                        'description'     => $sol->description ?? '',
                        'status'          => $matched ? 'Accepted' : (($run['status'] ?? '') === 'Runtime Error' ? 'Runtime Error' : 'Wrong Answer'),
                        'message'         => $matched ? 'Passed all checks.' : ($run['message'] ?? 'Wrong Answer'),
                        'passed'          => $qPassed,
                        'total'           => $qTotal,
                        'ratio'           => round($qPassed / $qTotal, 4),
                        'datasets'        => is_array($run['datasets'] ?? null) ? $run['datasets'] : [],
                        'executionTimeMs' => $run['executionTimeMs'] ?? 0,
                        'query'           => $studentSql,
                        'table'           => $run['table'] ?? null,
                        'comparisons'     => $run['comparisons'] ?? [],
                    ];
                }

                $secStatus = $partPassed === $partTotal && $sols->isNotEmpty()
                    ? 'Accepted'
                    : ($partPassed > 0 ? 'Partial' : 'Wrong Answer');
                $sections[] = [
                    'part'      => 'SQL',
                    'status'    => $secStatus,
                    'message'   => "{$partPassed}/{$partTotal} câu đúng.",
                    'passed'    => $partPassed,
                    'total'     => $partTotal,
                    'questions' => $qResults,
                ];
            } elseif (in_array($part, ['DDL', 'DML', 'TRIGGER'], true)) {
                $questions = $this->resolveStageQuestionsForGrading($problem, $part, $schemaSql, $seedSql, $selection);

                $qResults = [];
                $partPassed = 0;
                $partTotal = max(1, count($questions));
                $stageIds = array_map(fn ($q) => (string) ($q['id'] ?? 'q1'), $questions);
                $extractedStage = $this->extractQuestionScripts($rawPartScript, $stageIds);

                foreach ($questions as $q) {
                    $qid = (string) ($q['id'] ?? 'q1');
                    $studentScript = trim((string) ($extractedStage[$qid] ?? ''));
                    $totalQuestions++;

                    if ($studentScript === '') {
                        $qResults[] = [
                            'id'          => $qid,
                            'description' => $q['description'] ?? '',
                            'status'      => 'Not Answered',
                            'message'     => 'No SQL submitted for this question.',
                            'passed'      => 0,
                            'total'       => 1,
                            'ratio'       => 0.0,
                            'datasets'    => [],
                            'query'       => '',
                        ];
                        continue;
                    }

                    $startFrom = $q['startFrom'] ?? $q['start_from'] ?? ($part === 'DDL' ? 'empty' : 'provided');
                    $setupDdl = $q['setupDdl'] ?? $q['setup_ddl'] ?? '';
                    $setupDml = $q['setupDml'] ?? $q['setup_dml'] ?? '';
                    $probes = is_array($q['probes'] ?? null) ? $q['probes'] : [];
                    $expectedAnswer = $q['answer'] ?? '';

                    $actualRun = $this->validateStage([
                        'part'        => $part,
                        'schema'      => $schemaSql,
                        'seedData'    => $seedSql,
                        'prepareOnly' => false,
                        'question'    => [
                            'id'        => $qid,
                            'answer'    => $studentScript,
                            'startFrom' => $startFrom,
                            'setupDdl'  => $setupDdl,
                            'setupDml'  => $setupDml,
                            'probes'    => $probes,
                        ],
                    ], $schemaName, persist: true, isolated: true);

                    $matched = false;
                    $msg = $actualRun['message'] ?? '';
                    if (($actualRun['status'] ?? '') !== 'Error') {
                        $expectedRun = $this->referenceStageRun([
                            'part'        => $part,
                            'schema'      => $schemaSql,
                            'seedData'    => $seedSql,
                            'prepareOnly' => false,
                            'question'    => [
                                'id'        => $qid,
                                'answer'    => $expectedAnswer,
                                'startFrom' => $startFrom,
                                'setupDdl'  => $setupDdl,
                                'setupDml'  => $setupDml,
                                'probes'    => $probes,
                            ],
                        ]);
                        if ($part === 'DDL') {
                            $matched = $this->schemasMatch($actualRun['schemaTables'] ?? [], $expectedRun['schemaTables'] ?? [], !empty($q['checkColumnOrder']));
                        } elseif ($part === 'DML') {
                            $matched = $this->dataMatchesExpected($expectedRun['tables'] ?? [], $actualRun['tables'] ?? []);
                        } else {
                            $matched = $this->triggerMatchesExpected($actualRun, $expectedRun, $probes);
                        }
                        $msg = $matched ? 'Passed all checks.' : "{$part} result differs from expected state.";
                    }

                    if ($matched) {
                        $partPassed++;
                        $passedQuestions++;
                    }

                    $qResults[] = [
                        'id'              => $qid,
                        'description'     => $q['description'] ?? '',
                        'status'          => $matched ? 'Accepted' : (($actualRun['status'] ?? '') === 'Error' ? 'Runtime Error' : 'Wrong Answer'),
                        'message'         => $msg,
                        'passed'          => $matched ? 1 : 0,
                        'total'           => 1,
                        'ratio'           => $matched ? 1.0 : 0.0,
                        'datasets'        => [],
                        'executionTimeMs' => $actualRun['executionTimeMs'] ?? 0,
                        'query'           => $studentScript,
                        'tables'          => $actualRun['tables'] ?? [],
                        'schemaTables'    => $actualRun['schemaTables'] ?? [],
                    ];
                }

                $secStatus = $partPassed === $partTotal && !empty($questions)
                    ? 'Accepted'
                    : ($partPassed > 0 ? 'Partial' : 'Wrong Answer');
                $sections[] = [
                    'part'      => $part,
                    'status'    => $secStatus,
                    'message'   => "{$partPassed}/{$partTotal} câu đúng.",
                    'passed'    => $partPassed,
                    'total'     => $partTotal,
                    'questions' => $qResults,
                ];
            }
        }

        $outcomes = [];
        foreach ($sections as $section) {
            foreach ($section['questions'] ?? [] as $question) {
                $outcomes[] = ['part' => (string) $section['part'], 'id' => (string) $question['id'], 'passed' => ($question['status'] ?? '') === 'Accepted'];
            }
        }
        $score = QuestionScoring::score($outcomes, $selection, $maximum);
        $overallResult = ($totalQuestions > 0 && $passedQuestions === $totalQuestions)
            ? 'Accepted'
            : ($passedQuestions > 0 ? 'Partial' : 'Wrong Answer');
        $feedback = "Đúng {$passedQuestions}/{$totalQuestions} câu.";

        $subId = (string) Str::uuid();
        Submission::create([
            'id'            => $subId,
            'user_id'       => $user->id,
            'problem_id'    => $problem->id,
            'source'        => $source,
            'context'       => $context,
            'result'        => $overallResult,
            'score'         => $score,
            'feedback'      => $feedback,
            'query_text'    => implode("\n\n", $formattedParts),
            'database_type' => $databaseType,
            'schema_name'   => $schemaName,
            'submitted_at'  => now(),
        ]);

        WorkspaceSubmissionResult::updateOrCreate(
            ['submission_id' => $subId],
            ['sections' => $sections]
        );

        $scoreVisible = !$activity || (bool) $activity->show_scores_after_submit;

        return [
            'id'              => $subId,
            'sections'        => $scoreVisible ? $sections : [],
            'status'          => $scoreVisible ? $overallResult : 'Submitted',
            'message'         => $scoreVisible ? $feedback : 'Your submission has been saved. Scores are hidden by your instructor.',
            'score'           => $scoreVisible ? $score : null,
            'maxScore'        => $maximum,
            'scoreVisible'    => $scoreVisible,
            'submissionsUsed' => $used,
            'maxSubmissions'  => $activity ? $activity->max_submissions : null,
        ];
    }

    public function extractQuestionScripts(string $combined, array $questionIds): array
    {
        $combined = trim($combined);
        if ($combined === '') {
            return [];
        }

        $result = [];
        $parts = preg_split('/^--\s*solution:([^\r\n]+)\r?\n?/m', $combined, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (count($parts) > 1) {
            for ($i = 1; $i < count($parts); $i += 2) {
                $qid = trim($parts[$i]);
                $code = trim($parts[$i + 1] ?? '');
                if ($qid !== '') {
                    $result[$qid] = $code;
                }
            }
            return $result;
        }

        if (count($questionIds) === 1) {
            $result[(string) $questionIds[0]] = $combined;
        } elseif (!empty($questionIds)) {
            $result[(string) $questionIds[0]] = $combined;
        }

        return $result;
    }

    /**
     * Một kịch bản trigger khớp đáp án khi cả hai chạy được và cùng kết quả:
     * - cùng bị chặn (không đổi dữ liệu, hoặc trigger báo lỗi): khớp, không so thông báo lỗi;
     * - cùng không bị chặn: đổi cùng các bảng và dữ liệu sau kịch bản giống hệt.
     */
    public function triggerScenarioMatches(array $actual, array $expected): bool
    {
        if (empty($actual['ok']) || empty($expected['ok'])) {
            return false;
        }
        $blocked = !empty($expected['blocked']);
        if ($blocked !== !empty($actual['blocked'])) {
            return false;
        }
        if ($blocked) {
            return true;
        }

        // Thứ tự bảng đọc từ SQL Server không cố định giữa hai lượt chạy, nên so tập tên bảng chứ không so thứ tự.
        $names = function (array $tables): array {
            $tables = array_map(fn ($name) => strtolower((string) $name), $tables);
            sort($tables);

            return $tables;
        };

        return $names($actual['changedTables'] ?? []) === $names($expected['changedTables'] ?? [])
            && ($actual['dataHash'] ?? null) === ($expected['dataHash'] ?? null);
    }

    /**
     * Compare TRIGGER execution results using probe scenarios when defined, falling back to table snapshots.
     */
    public function triggerMatchesExpected(array $actualRun, array $expectedRun, array $probes = []): bool
    {
        $expScenarios = $expectedRun['scenarios'] ?? [];
        $actScenarios = $actualRun['scenarios'] ?? [];
        if (!empty($probes) && !empty($expScenarios)) {
            foreach ($expScenarios as $idx => $es) {
                if (!$this->triggerScenarioMatches($actScenarios[$idx] ?? [], $es)) {
                    return false;
                }
            }
            return true;
        }

        $byName = fn (array $tables) => collect($tables)->keyBy(fn ($t) => strtolower((string) ($t['name'] ?? '')))->sortKeys()->all();

        return $byName($actualRun['tables'] ?? []) == $byName($expectedRun['tables'] ?? []);
    }
}
