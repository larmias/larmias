<?php

declare(strict_types=1);

namespace Larmias\Database\Connections;

use Generator;
use PDO;
use Throwable;
use function array_map;
use function explode;
use function implode;
use function str_replace;

class MysqlConnection extends PDOConnection
{
    /**
     * 解析连接信息
     * @param array $config
     * @return string
     */
    public function parseDsn(array $config): string
    {
        if (!empty($config['dsn'])) {
            return $config['dsn'];
        }

        if (!empty($config['socket'])) {
            $dsn = 'mysql:unix_socket=' . $config['socket'];
        } elseif (!empty($config['port'])) {
            $dsn = 'mysql:host=' . $config['host'] . ';port=' . $config['port'];
        } else {
            $dsn = 'mysql:host=' . $config['host'];
        }
        $dsn .= ';dbname=' . $config['database'];

        if (!empty($config['charset'])) {
            $dsn .= ';charset=' . $config['charset'];
        }

        return $dsn;
    }

    /*
     * 游标查询
     */
    public function cursor(string $sql, array $bindings = [], array $options = []): Generator
    {
        if (!empty($options['unbuffered'])) {
            $buffered = $this->pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            try {
                yield from $this->getCursor($sql, $bindings);
            } finally {
                $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered === false ? true : (bool)$buffered);
            }

            return;
        }

        yield from $this->getCursor($sql, $bindings);
    }

    /**
     * 转义标识符
     * @param string $name
     * @return string
     */
    public function quoteIdentifier(string $name): string
    {
        return implode('.', array_map(
            static fn(string $segment): string => '`' . str_replace('`', '``', $segment) . '`',
            explode('.', $name)
        ));
    }

    /**
     * 获取表列信息
     * @param string $table
     * @return array
     * @throws Throwable
     */
    public function getTableColumnInfo(string $table): array
    {
        $sql = 'SHOW FULL COLUMNS FROM ' . $this->quoteIdentifier($table);
        $result = $this->query($sql)->getResultSet();
        $info = [];
        foreach ($result as $item) {
            $info[$item['Field']] = [
                'name' => $item['Field'],
                'type' => $item['Type'],
                'notnull' => 'NO' == $item['Null'],
                'default' => $item['Default'],
                'primary_key' => strtolower($item['Key']) == 'pri',
                'auto_incr' => strtolower($item['Extra']) == 'auto_increment',
                'comment' => $item['Comment'],
            ];
        }

        return $info;
    }
}