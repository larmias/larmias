<?php

declare(strict_types=1);

namespace Larmias\Database\Connections;

use Throwable;

use function explode;
use function is_string;
use function parse_str;
use function preg_match;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function trim;

class SqliteConnection extends PDOConnection
{
    /**
     * 每个连接实例的唯一序号，避免 spl_object_id 复用导致缓存串用.
     */
    private static int $connectionSequence = 0;

    private int $connectionId = 0;

    /**
     * @param array<mixed> $config
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config);
        $this->connectionId = ++self::$connectionSequence;
    }

    /**
     * @param array<mixed> $config
     */
    public function parseDsn(array $config): string
    {
        return 'sqlite:' . $config['database'];
    }

    /**
     * 获取表列信息.
     * @return array<mixed>
     * @throws Throwable
     */
    public function getTableColumnInfo(string $table): array
    {
        $schema = null;
        $tableName = $table;
        if (str_contains($table, '.')) {
            [$schema, $tableName] = explode('.', $table, 2);
        }

        if ($schema !== null && $schema !== '') {
            $sql = 'PRAGMA "' . str_replace('"', '""', $schema) . '".table_info( ' . $this->pdo->quote($tableName) . ' )';
        } else {
            $sql = 'PRAGMA table_info( ' . $this->pdo->quote($tableName) . ' )';
        }
        $result = $this->query($sql)->getResultSet();

        $masterSchema = ($schema !== null && $schema !== '') ? $schema : 'main';
        $createSql = $this->query(
            'SELECT sql FROM "' . str_replace('"', '""', $masterSchema) . '".sqlite_master WHERE type = ? AND name = ?',
            ['table', $tableName]
        )->getResultSet()[0]['sql'] ?? '';
        $createSql = is_string($createSql) ? $createSql : '';
        $withoutRowid = preg_match('/\bWITHOUT\s+ROWID\b/i', $createSql) === 1;
        $pkColumnDesc = preg_match('/\bPRIMARY\s+KEY\s+DESC\b/i', $createSql) === 1;

        $primaryKeyCount = 0;
        foreach ($result as $item) {
            if ((int) $item['pk'] > 0) {
                ++$primaryKeyCount;
            }
        }

        $info = [];

        foreach ($result as $item) {
            $primaryKey = (int) $item['pk'] > 0;
            $type = strtolower(trim((string) $item['type']));
            $info[$item['name']] = [
                'name' => $item['name'],
                'type' => $item['type'],
                'notnull' => (int) $item['notnull'] === 1,
                'default' => $item['dflt_value'],
                'primary_key' => $primaryKey,
                // sqlite 中只有单列的 INTEGER 主键 rowid 别名才是自增列，WITHOUT ROWID 与 PRIMARY KEY DESC 除外
                'auto_incr' => ! $withoutRowid && ! $pkColumnDesc && $primaryKeyCount === 1
                    && (int) $item['pk'] === 1 && $type === 'integer',
                'comment' => '',
            ];
        }

        return $info;
    }

    /**
     * SQLite 私有内存库（:memory:、空路径或 mode=memory 且非共享缓存）的表结构缓存按连接隔离.
     */
    protected function shouldScopeSchemaCacheToConnection(): bool
    {
        $database = (string) $this->getConfig('database', '');
        if ($database === '' || $database === ':memory:') {
            return true;
        }
        if (! str_starts_with($database, 'file:')) {
            return false;
        }

        $path = $database;
        $params = [];
        if (str_contains($database, '?')) {
            [$path, $queryString] = explode('?', $database, 2);
            parse_str($queryString, $params);
        }
        $mode = strtolower((string) ($params['mode'] ?? ''));
        $cache = strtolower((string) ($params['cache'] ?? ''));

        if ($cache === 'shared') {
            return false;
        }

        return $path === 'file::memory:' || $mode === 'memory';
    }

    protected function getSchemaCacheConnectionId(): string
    {
        return 'sqlite-' . $this->connectionId;
    }
}
