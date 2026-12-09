<?php

declare(strict_types=1);

namespace Larmias\Database\Connections;

use Throwable;
use function strtolower;

class SqliteConnection extends PDOConnection
{
    /**
     * @param array $config
     * @return string
     */
    public function parseDsn(array $config): string
    {
        return 'sqlite:' . $config['database'];
    }

    /**
     * 获取表列信息
     * @param string $table
     * @return array
     * @throws Throwable
     */
    public function getTableColumnInfo(string $table): array
    {
        $sql = 'PRAGMA table_info( ' . $this->pdo->quote($table) . ' )';
        $result = $this->query($sql)->getResultSet();

        $primaryKeyCount = 0;
        foreach ($result as $item) {
            if ((int)$item['pk'] > 0) {
                $primaryKeyCount++;
            }
        }

        $info = [];

        foreach ($result as $item) {
            $primaryKey = (int)$item['pk'] > 0;
            $info[$item['name']] = [
                'name' => $item['name'],
                'type' => $item['type'],
                'notnull' => 1 === (int)$item['notnull'],
                'default' => $item['dflt_value'],
                'primary_key' => $primaryKey,
                // sqlite 中只有单列的 INTEGER 主键才是 rowid 别名，即自增列
                'auto_incr' => $primaryKeyCount === 1 && (int)$item['pk'] === 1
                    && strtolower((string)$item['type']) === 'integer',
                'comment' => '',
            ];
        }

        return $info;
    }
}
