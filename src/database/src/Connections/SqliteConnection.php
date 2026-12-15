<?php

declare(strict_types=1);

namespace Larmias\Database\Connections;

use Throwable;
use function explode;
use function parse_str;
use function str_contains;
use function str_starts_with;
use function strtolower;

class SqliteConnection extends PDOConnection
{
    /**
     * 每个连接实例的唯一序号，避免 spl_object_id 复用导致缓存串用
     * @var int
     */
    private static int $connectionSequence = 0;

    /**
     * @var int
     */
    private int $connectionId = 0;

    /**
     * @param array $config
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config);
        $this->connectionId = ++self::$connectionSequence;
    }

    /**
     * SQLite 私有内存库（:memory:、空路径或 mode=memory 且非共享缓存）的表结构缓存按连接隔离
     * @return bool
     */
    protected function shouldScopeSchemaCacheToConnection(): bool
    {
        $database = (string)$this->getConfig('database', '');
        if ($database === '' || $database === ':memory:') {
            return true;
        }
        if (!str_starts_with($database, 'file:')) {
            return false;
        }

        $params = [];
        if (str_contains($database, '?')) {
            [, $queryString] = explode('?', $database, 2);
            parse_str($queryString, $params);
        }
        $mode = strtolower((string)($params['mode'] ?? ''));
        $cache = strtolower((string)($params['cache'] ?? ''));

        if ($mode === 'memory' && $cache !== 'shared') {
            return true;
        }

        return $database === 'file::memory:' && $cache !== 'shared';
    }

    /**
     * @return string
     */
    protected function getSchemaCacheConnectionId(): string
    {
        return 'sqlite-' . $this->connectionId;
    }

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
