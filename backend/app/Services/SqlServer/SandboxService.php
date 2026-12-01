<?php

namespace App\Services\SqlServer;

use Exception;
use Illuminate\Support\Facades\DB;

class SandboxService
{
    protected string $connection = 'sqlsrv';

    /**
     * Generate a deterministic, SQL-Server-safe schema name for a student's work
     * on a given problem within a context (Assignment, ExamSession, or Practice).
     */
    public function studentSchemaName(string $userId, string $context, string $problemId): string
    {
        $ctx = $context !== '' ? $context : 'Practice';
        return 'sv_' . substr(md5("{$userId}:{$ctx}:{$problemId}"), 0, 24);
    }

    public function sanitizeSchemaName(string $schemaName): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_]/', '_', $schemaName) ?? '';
        if ($clean === '') {
            throw new \InvalidArgumentException('Invalid schema name.');
        }
        return substr($clean, 0, 128);
    }

    /**
     * Ensure the given schema exists in SQL Server.
     */
    /** Schema đã tồn tại chưa (chỉ đọc, không tạo). */
    public function schemaExists(\PDO $pdo, string $schemaName): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM sys.schemas WHERE name = ?');
        $stmt->execute([$this->sanitizeSchemaName($schemaName)]);

        return (bool) $stmt->fetchColumn();
    }

    public function ensureSchema(\PDO $pdo, string $schemaName): void
    {
        $safe = $this->sanitizeSchemaName($schemaName);
        $stmt = $pdo->prepare('SELECT 1 FROM sys.schemas WHERE name = ?');
        $stmt->execute([$safe]);
        if (!$stmt->fetchColumn()) {
            $pdo->exec("CREATE SCHEMA [{$safe}]");
        }
    }

    /**
     * Drop all triggers, foreign keys, views/routines, and tables inside a schema
     * without dropping the schema itself.
     */
    public function cleanSchema(\PDO $pdo, string $schemaName): void
    {
        $safe = $this->sanitizeSchemaName($schemaName);
        // `dbo` giữ các thủ tục quản lý sandbox; không bao giờ dọn schema hệ thống.
        if (preg_match('/^(dbo|sys|guest|information_schema|db_[a-z]+)$/i', $safe)) {
            throw new \InvalidArgumentException("Refusing to clean the {$safe} schema.");
        }
        // Đường nhanh cho schema trống hoặc chưa tồn tại (trigger và khóa ngoại chỉ có khi còn bảng).
        $stmt = $pdo->prepare(
            'SELECT (SELECT COUNT(*) FROM sys.objects WHERE schema_id = SCHEMA_ID(?))
                  + (SELECT COUNT(*) FROM sys.types WHERE schema_id = SCHEMA_ID(?) AND is_user_defined = 1)'
        );
        $stmt->execute([$safe, $safe]);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($count === 0) {
            return;
        }

        // 1. Drop all triggers on tables in this schema
        $trStmt = $pdo->prepare(
            "SELECT tr.name FROM sys.triggers tr
             JOIN sys.tables t ON t.object_id = tr.parent_id
             WHERE t.schema_id = SCHEMA_ID(?) AND t.is_ms_shipped = 0"
        );
        $trStmt->execute([$safe]);
        foreach ($trStmt->fetchAll(\PDO::FETCH_COLUMN) as $trig) {
            $qTrig = str_replace(']', ']]', $trig);
            $pdo->exec("DROP TRIGGER IF EXISTS [{$safe}].[{$qTrig}]");
        }

        // 2. Drop all foreign keys on tables in this schema (or referencing tables in this schema)
        $fkStmt = $pdo->prepare(
            "SELECT SCHEMA_NAME(t.schema_id) AS schema_name, t.name AS table_name, fk.name AS fk_name
             FROM sys.foreign_keys fk
             JOIN sys.tables t ON t.object_id = fk.parent_object_id
             JOIN sys.tables rt ON rt.object_id = fk.referenced_object_id
             WHERE (t.schema_id = SCHEMA_ID(?) OR rt.schema_id = SCHEMA_ID(?))
               AND t.is_ms_shipped = 0"
        );
        $fkStmt->execute([$safe, $safe]);
        foreach ($fkStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $sName = str_replace(']', ']]', $row['schema_name']);
            $tName = str_replace(']', ']]', $row['table_name']);
            $fkName = str_replace(']', ']]', $row['fk_name']);
            $pdo->exec("ALTER TABLE [{$sName}].[{$tName}] DROP CONSTRAINT IF EXISTS [{$fkName}]");
        }

        // 3. Bảng có lịch sử (temporal) phải tắt versioning trước khi xóa.
        $temporal = $pdo->prepare('SELECT name FROM sys.tables WHERE schema_id = SCHEMA_ID(?) AND temporal_type = 2');
        $temporal->execute([$safe]);
        if ($temporal->fetchAll(\PDO::FETCH_COLUMN) !== []) {
            // Cần quyền CONTROL nên đi qua thủ tục có chữ ký.
            $unversion = $pdo->prepare('EXEC dbo.sandbox_unversion ?');
            $unversion->execute([$safe]);
            while ($unversion->nextRowset()) {
            }
        }

        // 4. Mọi đối tượng còn lại. Đối tượng phụ thuộc nhau (SCHEMABINDING, kiểu đang được dùng...) xóa được ở lượt
        // sau, nên lặp đến khi hết hoặc không xóa thêm được gì.
        $remaining = $pdo->prepare(
            "SELECT kind, name FROM (
                 SELECT CASE o.type WHEN 'V' THEN 'VIEW' WHEN 'P' THEN 'PROCEDURE' WHEN 'U' THEN 'TABLE'
                            WHEN 'SO' THEN 'SEQUENCE' WHEN 'SN' THEN 'SYNONYM' WHEN 'R' THEN 'RULE' WHEN 'D' THEN 'DEFAULT'
                            ELSE 'FUNCTION' END AS kind, o.name COLLATE DATABASE_DEFAULT AS name
                 FROM sys.objects o
                 WHERE o.schema_id = SCHEMA_ID(?) AND o.is_ms_shipped = 0 AND o.parent_object_id = 0
                   AND o.type IN ('V', 'P', 'FN', 'IF', 'TF', 'U', 'SO', 'SN', 'R', 'D')
                 UNION ALL
                 SELECT 'TYPE', t.name COLLATE DATABASE_DEFAULT
                 FROM sys.types t WHERE t.schema_id = SCHEMA_ID(?) AND t.is_user_defined = 1
             ) x
             ORDER BY CASE kind WHEN 'VIEW' THEN 1 WHEN 'PROCEDURE' THEN 2 WHEN 'TABLE' THEN 3 WHEN 'TYPE' THEN 9 ELSE 5 END"
        );

        do {
            $remaining->execute([$safe, $safe]);
            $objects = $remaining->fetchAll(\PDO::FETCH_NUM);
            $remaining->closeCursor();
            $dropped = 0;
            $error = null;
            foreach ($objects as [$kind, $name]) {
                $qName = str_replace(']', ']]', $name);
                try {
                    $pdo->exec("DROP {$kind} [{$safe}].[{$qName}]");
                    $dropped++;
                } catch (\PDOException $e) {
                    $error = $e;
                }
            }
        } while ($objects !== [] && $dropped > 0);

        if ($objects !== [] && $error !== null) {
            throw $error;
        }
    }

    /**
     * List user table names currently existing in the given schema.
     */
    public function listTables(\PDO $pdo, string $schemaName): array
    {
        $safe = $this->sanitizeSchemaName($schemaName);
        $stmt = $pdo->prepare(
            "SELECT name FROM sys.tables WHERE schema_id = SCHEMA_ID(?) AND is_ms_shipped = 0 ORDER BY name"
        );
        $stmt->execute([$safe]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: [];
    }

    /**
     * Drop isolated schema, its objects and its sandbox users.
     */
    public function dropSchema(string $schemaName): bool
    {
        try {
            SandboxLock::run(function () use ($schemaName) {
                /** @var \PDO $pdo */
                $pdo = DB::connection($this->connection)->getPdo();
                $safe = $this->sanitizeSchemaName($schemaName);
                $this->cleanSchema($pdo, $safe);
                $statement = $pdo->prepare('EXEC dbo.sandbox_drop ?');
                $statement->execute([$safe]);
                while ($statement->nextRowset()) {
                }
            });

            return true;
        } catch (Exception $e) {
            report($e);

            return false;
        }
    }

    /**
     * Mọi schema của sandbox (`sv_*`, `exp_*`, `stu_*`) và số đối tượng bên trong. Lỗi kết nối ném ra cho nơi gọi.
     *
     * @return array<string, int> tên schema => số đối tượng
     */
    public function listSandboxSchemas(): array
    {
        $rows = DB::connection($this->connection)->select(
            "SELECT s.name AS name, COUNT(o.object_id) AS objects
             FROM sys.schemas s LEFT JOIN sys.objects o ON o.schema_id = s.schema_id
             WHERE s.name LIKE 'sv[_]%' OR s.name LIKE 'exp[_]%' OR s.name LIKE 'stu[_]%'
             GROUP BY s.name"
        );

        $schemas = [];
        foreach ($rows as $row) {
            $schemas[(string) $row->name] = (int) $row->objects;
        }

        return $schemas;
    }

    /** Xóa một schema sandbox cùng user của nó. */
    public function removeSandboxSchema(string $schemaName, bool $hasObjects): bool
    {
        // Schema không có đối tượng vẫn có thể còn kiểu dữ liệu và luôn có user đi kèm, nên luôn xóa đầy đủ.
        return $this->dropSchema($schemaName);
    }
}
