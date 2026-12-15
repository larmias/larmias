<?php

declare(strict_types=1);

namespace Larmias\Database\Connections;

use Generator;
use Larmias\Database\Contracts\ExecuteResultInterface;
use Larmias\Database\Entity\ExecuteResult;
use Larmias\Database\Events\QueryExecuted;
use Larmias\Database\Events\StatementPrepared;
use Larmias\Database\Events\TransactionBeginning;
use Larmias\Database\Events\TransactionCommitted;
use Larmias\Database\Events\TransactionRolledBack;
use Larmias\Database\Exceptions\BindParamException;
use Larmias\Database\Exceptions\PDOException;
use Larmias\Database\Exceptions\PostCommitException;
use Larmias\Database\Exceptions\StatementOutcomeUnknownException;
use Larmias\Database\Exceptions\TransactionException;
use PDO;
use PDOStatement;
use Stringable;
use Throwable;
use Closure;
use function array_key_exists;
use function array_keys;
use function spl_object_id;
use function is_numeric;
use function Larmias\Support\throw_unless;
use function strlen;
use function microtime;
use function str_starts_with;
use function round;
use function gettype;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_encode;
use function preg_match;
use function get_debug_type;
use function str_replace;
use function stripos;
use function trim;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

abstract class PDOConnection extends Connection
{
    /**
     * 连接配置
     * @var array
     */
    protected array $config = [
        'host' => '127.0.0.1',
        'port' => 3306,
        'username' => '',
        'password' => '',
        'database' => '',
        'charset' => 'utf8mb4',
        'dsn' => '',
        'socket' => '',
        'options' => [],
        'prefix' => '',
        'retry_times' => 1,
        'savepoints' => true,
    ];

    /**
     * @var PDO
     */
    protected PDO $pdo;

    /**
     * PDO选项
     * @var array
     */
    protected array $options = [
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_ORACLE_NULLS => PDO::NULL_NATURAL,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    /**
     * 服务器断线标识字符.
     * @var string[]
     */
    protected array $breakMatchStr = [
        'server has gone away',
        'no connection to the server',
        'Lost connection',
        'is dead or not enabled',
        'Error while sending',
        'decryption failed or bad record mac',
        'server closed the connection unexpectedly',
        'SSL connection has been closed unexpectedly',
        'Error writing data to the connection',
        'failed with errno',
        'child connection forced to terminate due to client_idle_limit',
        'reset by peer',
        'Physical connection is not usable',
        'TCP Provider: Error code 0x68',
        'ORA-03114',
        'Packets out of order. Expected',
        'Adaptive Server connection failed',
        'Communication link failure',
        'connection is no longer usable',
        'Login timeout expired',
        'SQLSTATE[HY000] [2002] Connection refused',
        'The connection is broken and recovery is not possible. The connection is marked by the client driver as unrecoverable. No attempt was made to restore the connection.',
        'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo failed: Try again',
        'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo failed: Name or service not known',
        'SQLSTATE[HY000]: General error: 7 SSL SYSCALL error: EOF detected',
        'SQLSTATE[HY000] [2002] Connection timed out',
        'SSL: Connection timed out',
    ];

    /**
     * 可重试的错误标识字符（语句已被服务端回滚，可安全重试）.
     * @var string[]
     */
    protected array $retryMatchStr = [
        'Resource deadlock avoided',
        'Deadlock found when trying to get lock',
        'Lock wait timeout exceeded',
        'query_wait_timeout',
        'The last transaction was aborted due to Seamless Scaling',
    ];

    /**
     * 是否支持事务保存点
     * @var bool
     */
    protected bool $supportsSavepoints = true;

    /**
     * 当前事务层级
     * @var int
     */
    protected int $transactionLevel = 0;

    /**
     * 关闭保存点时嵌套层已回滚：整体事务不能再提交
     * @var bool
     */
    protected bool $transactionRollbackOnly = false;

    /**
     * 保存点名称前缀
     * @var string
     */
    protected string $savepointPrefix = 'savepoint_';

    /**
     * 当前连接使用过的表结构缓存键，用于关闭/重连时清理
     * @var array<string, bool>
     */
    protected array $usedSchemaCacheKeys = [];

    /**
     * 执行语句
     * @param string $sql
     * @param array $bindings
     * @return ExecuteResultInterface
     * @throws Throwable
     */
    public function execute(string $sql, array $bindings = []): ExecuteResultInterface
    {
        $statement = $this->executeStatement($sql, $bindings);

        return new ExecuteResult(
            executeSql: $this->executeSql,
            executeBindings: $this->executeBindings,
            executeTime: $this->executeTime,
            rowCount: $statement->rowCount(),
            insertId: $this->extractInsertId($statement, $sql),
        );
    }

    /**
     * 获取插入语句的返回值
     * @param PDOStatement $statement
     * @param string $sql
     * @return string|null
     */
    protected function extractInsertId(PDOStatement $statement, string $sql): ?string
    {
        return $this->isInsertSql($sql) ? $this->getLastInsertId() : null;
    }

    /**
     * 查询结果集
     * @param string $sql
     * @param array $bindings
     * @return ExecuteResultInterface
     * @throws Throwable
     */
    public function query(string $sql, array $bindings = []): ExecuteResultInterface
    {
        $statement = $this->executeStatement($sql, $bindings);
        return new ExecuteResult(
            executeSql: $this->executeSql,
            executeBindings: $this->executeBindings,
            executeTime: $this->executeTime,
            resultSet: $statement->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /**
     * 游标查询
     * @param string $sql
     * @param array $bindings
     * @param array $options
     * @return Generator
     * @throws Throwable
     */
    public function cursor(string $sql, array $bindings = [], array $options = []): Generator
    {
        return $this->getCursor($sql, $bindings);
    }

    /**
     * @throws Throwable
     */
    public function getCursor(string $sql, array $bindings = []): Generator
    {
        $statement = $this->executeStatement($sql, $bindings);
        try {
            while ($result = $statement->fetch(PDO::FETCH_ASSOC)) {
                yield new ExecuteResult(
                    executeSql: $this->executeSql,
                    executeBindings: $this->executeBindings,
                    executeTime: $this->executeTime,
                    resultSet: $result,
                );
            }
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * 执行预处理
     * @param string $sql
     * @param array $bindings
     * @return PDOStatement
     * @throws Throwable
     */
    public function executeStatement(string $sql, array $bindings = []): PDOStatement
    {
        $this->executeSql = $sql;
        $this->executeBindings = $bindings;

        $retryTimes = (int)$this->getConfig('retry_times', 1);
        $inTransaction = $this->inTransaction();
        $attempt = 0;

        while (true) {
            $started = false;
            $beginTime = microtime(true);
            try {
                $prepare = $this->prepareStatement($sql, $bindings);
                $started = true;
                $prepare->execute();
                break;
            } catch (\PDOException $e) {
                $isBreak = $this->isBreak($e);

                if ($isBreak) {
                    $this->close();
                    if ($started) {
                        throw new StatementOutcomeUnknownException(
                            $e, $this->config, $this->buildSql($sql, $bindings), 10500, $e
                        );
                    }
                }

                // 事务中的语句不可重试：断线后事务已丢失，重试会造成部分提交
                if ($attempt >= $retryTimes || $inTransaction || !($isBreak || $this->isRetryable($e))) {
                    throw new PDOException($e, $this->config, $this->buildSql($sql, $bindings), 10500, $e);
                }

                $attempt++;
            }
        }

        $this->executeTime = round(microtime(true) - $beginTime, 6);
        $this->dispatch(new QueryExecuted($this, $sql, $bindings, $this->executeTime));
        return $prepare;
    }

    /**
     * 准备语句并绑定参数
     * @param string $sql
     * @param array $bindings
     * @return PDOStatement
     * @throws Throwable
     */
    protected function prepareStatement(string $sql, array $bindings = []): PDOStatement
    {
        if (!$this->isConnected()) {
            $this->connect();
        }

        $prepare = $this->pdo->prepare($sql);

        if (!empty($bindings)) {
            $prepare = $this->bindValue($prepare, $bindings);
        }

        $this->dispatch(new StatementPrepared($this, $prepare));

        return $prepare;
    }

    /**
     * 绑定参数
     * @param PDOStatement $statement
     * @param array $bindings
     * @return PDOStatement
     */
    public function bindValue(PDOStatement $statement, array $bindings = []): PDOStatement
    {
        foreach ($bindings as $key => $value) {
            $param = is_numeric($key) ? $key + 1 : ':' . $key;
            $type = $this->getBindType($value);
            $result = $statement->bindValue($param, $value, $type);
            if (!$result) {
                throw new BindParamException(sprintf(
                    'Error occurred when binding parameters type: %d,param:%s,value:%s', $type, $param, $value
                ), $this->config, $this->executeSql, $bindings);
            }
        }

        return $statement;
    }

    /**
     * 构建SQL语句
     * @param string $sql
     * @param array $bindings
     * @return string
     */
    public function buildSql(string $sql, array $bindings = []): string
    {
        $positional = [];
        $named = [];
        foreach ($bindings as $key => $value) {
            if (is_numeric($key)) {
                $positional[] = $value;
            } else {
                $named[$key] = $value;
            }
        }

        $result = '';
        $length = strlen($sql);
        $index = 0;
        $position = 0;
        $quote = null;

        while ($index < $length) {
            $char = $sql[$index];

            if ($quote !== null) {
                $result .= $char;
                if ($char === '\\' && $index + 1 < $length) {
                    $result .= $sql[$index + 1];
                    $index += 2;
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                $index++;
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $result .= $char;
                $index++;
                continue;
            }

            if ($char === '?' && array_key_exists($position, $positional)) {
                $result .= $this->quoteValue($positional[$position]);
                $position++;
                $index++;
                continue;
            }

            if ($char === ':'
                && preg_match('/:([a-zA-Z_][a-zA-Z0-9_]*)/A', $sql, $matches, 0, $index) === 1
                && array_key_exists($matches[1], $named)) {
                $result .= $this->quoteValue($named[$matches[1]]);
                $index += strlen($matches[0]);
                continue;
            }

            $result .= $char;
            $index++;
        }

        return trim($result);
    }

    /**
     * 转义绑定值，仅用于日志与异常信息
     * @param mixed $value
     * @return string
     */
    protected function quoteValue(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_float($value) => (string)$value,
            is_string($value) => $this->quoteString($value),
            is_array($value) => $this->quoteString((string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            is_object($value) => $this->quoteString(get_debug_type($value)),
            default => $this->quoteString((string)$value),
        };
    }

    /**
     * @param string $value
     * @return string
     */
    protected function quoteString(string $value): string
    {
        if ($this->isConnected()) {
            $quoted = $this->pdo->quote($value);
            if (is_string($quoted)) {
                return $quoted;
            }
        }

        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    /**
     * 获取绑定类型
     * @param mixed $value
     * @return int
     */
    protected function getBindType(mixed $value): int
    {
        return match (gettype($value)) {
            'integer' => PDO::PARAM_INT,
            'boolean' => PDO::PARAM_BOOL,
            'NULL' => PDO::PARAM_NULL,
            default => PDO::PARAM_STR
        };
    }

    /**
     * 解析连接信息
     * @param array $config
     * @return string
     */
    abstract public function parseDsn(array $config): string;

    /**
     * 获取表列信息
     * @param string $table
     * @return array
     */
    abstract public function getTableColumnInfo(string $table): array;

    /**
     * 获取数据表信息
     * @param string $table
     * @param bool $force
     * @return array
     */
    public function getSchemaInfo(string $table, bool $force = false): array
    {
        if (str_contains($table, '.')) {
            $schema = $table;
        } else {
            $schema = $this->getConfig('database') . '.' . $table;
        }

        $cacheKey = $this->getSchemaCacheKey($schema);
        $this->usedSchemaCacheKeys[$cacheKey] = true;
        if ($force || !isset(Schema::$cache[$cacheKey])) {
            Schema::$cache[$cacheKey] = $this->getTableColumnInfo($table);
        }
        $columnInfo = Schema::$cache[$cacheKey];
        $type = [];
        $primaryKey = [];
        $autoIncr = [];
        foreach ($columnInfo as $field => $info) {
            $type[$field] = Schema::getFieldType($info['type']);
            if ($info['primary_key']) {
                $primaryKey[] = $field;
            }
            if ($info['auto_incr']) {
                $autoIncr[] = $field;
            }
        }

        return [
            'fields' => array_keys($columnInfo),
            'type' => $type,
            'primaryKey' => $primaryKey,
            'autoIncr' => $autoIncr,
            'raw' => $columnInfo,
        ];
    }

    /**
     * 获取缓存key
     * @param string $schema
     * @return string
     */
    protected function getSchemaCacheKey(string $schema): string
    {
        $key = static::class . '@' . $this->getConfig('host') . ':' . $this->getConfig('port')
            . '@' . $this->getConfig('username') . '@' . $schema;
        if ($this->shouldScopeSchemaCacheToConnection()) {
            $key .= '@connection:' . $this->getSchemaCacheConnectionId();
        }
        return $key;
    }

    /**
     * 表结构缓存是否需要绑定到当前连接（例如 SQLite 私有内存库）
     * @return bool
     */
    protected function shouldScopeSchemaCacheToConnection(): bool
    {
        return false;
    }

    /**
     * 当前连接的表结构缓存作用域标识
     * @return string
     */
    protected function getSchemaCacheConnectionId(): string
    {
        return (string)spl_object_id($this);
    }

    /**
     * 清理当前连接使用过的表结构缓存
     * @return void
     */
    protected function flushSchemaCache(): void
    {
        if (!$this->shouldScopeSchemaCacheToConnection()) {
            return;
        }
        foreach (array_keys($this->usedSchemaCacheKeys) as $key) {
            Schema::flush($key);
        }
        $this->usedSchemaCacheKeys = [];
    }

    /**
     * @param string|null $name
     * @return string|null
     */
    public function getLastInsertId(?string $name = null): ?string
    {
        $insertId = $this->pdo->lastInsertId($name);
        return $insertId === false ? null : $insertId;
    }

    /**
     * @param string $sql
     * @return bool
     */
    public function isInsertSql(string $sql): bool
    {
        $sql = strtoupper($sql);
        return str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'REPLACE');
    }

    /**
     * 开启事务，嵌套时使用保存点
     * @return void
     * @throws Throwable
     */
    public function beginTransaction(): void
    {
        $this->syncTransactionLevel();

        if ($this->transactionLevel === 0) {
            throw_unless($this->pdo->beginTransaction(), TransactionException::class, 'Transaction begin failed.');
            $this->transactionLevel = 1;
            $this->transactionRollbackOnly = false;
            $this->dispatch(new TransactionBeginning($this));
            return;
        }

        if ($this->supportsSavepoints()) {
            $this->execSavepoint('SAVEPOINT ' . $this->getSavepointName($this->transactionLevel));
        }

        $this->transactionLevel++;
    }

    /**
     * 提交事务，嵌套时释放保存点
     * @return void
     * @throws Throwable
     */
    public function commit(): void
    {
        $this->syncTransactionLevel();

        if ($this->transactionLevel === 0) {
            throw new TransactionException('No active transaction.');
        }

        if ($this->transactionLevel === 1) {
            if ($this->transactionRollbackOnly) {
                // 嵌套层已回滚而又没有保存点可用：只能整体回滚，并让调用方知道事务没有提交
                throw_unless($this->pdo->rollBack(), TransactionException::class, 'Transaction rollback failed.');
                $this->transactionLevel = 0;
                $this->transactionRollbackOnly = false;
                $this->dispatch(new TransactionRolledBack($this));

                throw new TransactionException('Transaction rolled back: a nested transaction rolled back while savepoints are disabled');
            }

            throw_unless($this->pdo->commit(), TransactionException::class, 'Transaction commit failed.');
            $this->transactionLevel = 0;
            $this->transactionRollbackOnly = false;
            try {
                $this->dispatch(new TransactionCommitted($this));
            } catch (Throwable $e) {
                throw new PostCommitException($e);
            }
            return;
        }

        if ($this->supportsSavepoints()) {
            $this->execSavepoint('RELEASE SAVEPOINT ' . $this->getSavepointName($this->transactionLevel - 1));
        }

        $this->transactionLevel--;
    }

    /**
     * 回滚事务，嵌套时回滚到保存点
     * @return void
     * @throws Throwable
     */
    public function rollback(): void
    {
        $this->syncTransactionLevel();

        if ($this->transactionLevel === 0) {
            throw new TransactionException('No active transaction.');
        }

        if ($this->transactionLevel === 1) {
            throw_unless($this->pdo->rollBack(), TransactionException::class, 'Transaction rollback failed.');
            $this->transactionLevel = 0;
            $this->transactionRollbackOnly = false;
            $this->dispatch(new TransactionRolledBack($this));
            return;
        }

        if ($this->supportsSavepoints()) {
            $savepoint = $this->getSavepointName($this->transactionLevel - 1);
            $this->execSavepoint('ROLLBACK TO SAVEPOINT ' . $savepoint);
            $this->execSavepoint('RELEASE SAVEPOINT ' . $savepoint);
        } else {
            // 没有保存点时内层无法单独撤销，整条事务只能回滚
            $this->transactionRollbackOnly = true;
        }

        $this->transactionLevel--;
    }

    /**
     * 同步事务层级，处理隐式提交导致的层级失效
     * @return void
     */
    protected function syncTransactionLevel(): void
    {
        if ($this->transactionLevel > 0 && $this->isConnected() && !$this->pdo->inTransaction()) {
            $this->transactionLevel = 0;
            $this->transactionRollbackOnly = false;
        }
    }

    /**
     * 获取保存点名称
     * @param int $level
     * @return string
     */
    protected function getSavepointName(int $level): string
    {
        return $this->savepointPrefix . $level;
    }

    /**
     * 执行保存点语句
     * @param string $sql
     * @return void
     * @throws Throwable
     */
    protected function execSavepoint(string $sql): void
    {
        if ($this->pdo->exec($sql) === false) {
            throw new TransactionException('Transaction savepoint failed: ' . $sql);
        }
    }

    /**
     * 事务闭包
     * @param Closure $callback
     * @return mixed
     * @throws Throwable
     */
    public function transaction(Closure $callback): mixed
    {
        $this->beginTransaction();
        try {
            $result = $callback();
            $this->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->inTransaction()) {
                try {
                    $this->rollback();
                } catch (Throwable) {
                    $this->close();
                }
            }
            throw $e;
        }
    }

    /**
     * @return bool
     */
    public function inTransaction(): bool
    {
        return $this->isConnected() && $this->pdo->inTransaction();
    }

    /**
     * @return bool
     */
    public function connect(): bool
    {
        $this->flushSchemaCache();
        $this->pdo = new PDO($this->parseDsn($this->config), $this->config['username'], $this->config['password'], $this->getOptions());
        return true;
    }

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return isset($this->pdo);
    }

    /**
     * @return bool
     */
    public function ping(): bool
    {
        try {
            if (!$this->isConnected()) {
                return false;
            }

            $this->query('select 1');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return bool
     */
    public function reset(): bool
    {
        if ($this->inTransaction()) {
            $this->pdo->rollBack();
        }

        $this->transactionLevel = 0;
        $this->transactionRollbackOnly = false;
        $this->executeSql = '';
        $this->executeBindings = [];
        $this->executeTime = 0.0;

        return true;
    }

    /**
     * @return bool
     */
    public function close(): bool
    {
        $this->flushSchemaCache();
        unset($this->pdo);
        $this->transactionLevel = 0;
        $this->transactionRollbackOnly = false;
        return true;
    }

    /**
     * @return PDO
     */
    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @return array
     */
    protected function getOptions(): array
    {
        // 用户配置优先，且必须保留 PDO 属性的整型键
        return ($this->config['options'] ?? []) + $this->options;
    }

    /**
     * 是否断线
     * @param Throwable $e
     * @return bool
     */
    protected function isBreak(Throwable $e): bool
    {
        return $this->matchError($e, $this->breakMatchStr);
    }

    /**
     * 是否为可重试的错误
     * @param Throwable $e
     * @return bool
     */
    protected function isRetryable(Throwable $e): bool
    {
        return $this->matchError($e, $this->retryMatchStr);
    }

    /**
     * @param Throwable $e
     * @param string[] $matchStr
     * @return bool
     */
    protected function matchError(Throwable $e, array $matchStr): bool
    {
        $error = $e->getMessage();
        foreach ($matchStr as $msg) {
            if (false !== stripos($error, $msg)) {
                return true;
            }
        }

        return false;
    }
}
