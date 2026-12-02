<?php

namespace App\Database;

use Illuminate\Database\Connectors\SqlServerConnector;
use PDO;

/**
 * Kết nối SQL Server có thời gian chờ, để câu lệnh treo hoặc chờ khóa không giữ tiến trình PHP mãi.
 *
 * Mã SQL chạy trên cùng kết nối vẫn đổi được LOCK_TIMEOUT; thời gian chờ truy vấn do driver giữ.
 */
class SandboxSqlServerConnector extends SqlServerConnector
{
    public function connect(array $config)
    {
        $pdo = parent::connect($config);

        $queryTimeout = (int) ($config['query_timeout'] ?? 0);
        if ($queryTimeout > 0 && defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $pdo->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, $queryTimeout);
        }

        $lockTimeoutMs = (int) ($config['lock_timeout_ms'] ?? 0);
        if ($lockTimeoutMs > 0) {
            $pdo->exec("SET LOCK_TIMEOUT {$lockTimeoutMs}");
        }

        return $pdo;
    }
}
