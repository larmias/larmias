# 数据库

`larmias/database` 提供 PDO 连接管理、链式查询构造器与轻量 ORM 模型，内置 MySQL / SQLite / PostgreSQL 驱动和连接池。查询构造器与模型共享同一套 Builder，支持字段过滤、类型转换、关联、软删除、模型事件与查询作用域。

整体调用链：

```text
Db 门面 ──▶ DbManager ──▶ DbProxy（按连接名缓存）──▶ DbPool ──▶ MysqlConnection / SqliteConnection / PgsqlConnection
                                   │
                                   └── newQuery() ──▶ Query ──▶ MysqlBuilder / SqliteBuilder / PgsqlBuilder
                                   └── newModelQuery() ──▶ Model\Query
```

## 安装与配置

```bash
composer require larmias/database
```

发布配置 `config/database.php`（模板见 `src/database/publish/database.php`）：

```php
use function Larmias\Support\env;

return [
    'default' => env('DB_DEFAULT', 'mysql'),
    'connections' => [
        'mysql' => [
            // 连接类型：mysql / sqlite / pgsql（postgres、postgresql 等价），或完整的连接类名
            'type' => env('DB_CONNECTION', 'mysql'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int)env('DB_PORT', 3306),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', 'root'),
            'database' => env('DB_DATABASE', 'test'),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            // 直接指定 DSN 时优先级最高，可替代 host/port/database
            'dsn' => '',
            // Unix Socket，优先级高于 host/port
            'socket' => '',
            // 额外 PDO 选项
            'options' => [],
            // 表前缀
            'prefix' => '',
            // 断线/可重试错误的最大重试次数（事务中的语句不重试）
            'retry_times' => 1,
            // 可选：自定义查询类与构造器类
            // 'query_class' => \App\Database\Query::class,
            // 'model_query_class' => \App\Database\ModelQuery::class,
            // 'builder_class' => \App\Database\Builder::class,
            'pool' => [
                'min_active' => 1,
                'max_active' => 20,
                'wait_timeout' => 3.0,
                'heartbeat' => 60.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => 0.0,
            ],
        ],
        'sqlite' => [
            'type' => 'sqlite',
            // 数据库文件路径，或 :memory:
            'database' => env('DB_SQLITE_DATABASE', ':memory:'),
            'prefix' => env('DB_SQLITE_PREFIX', ''),
            'options' => [],
            'pool' => [
                'min_active' => 1,
                'max_active' => 10,
                'wait_timeout' => 3.0,
                'heartbeat' => 0.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => 0.0,
            ],
        ],
        'pgsql' => [
            // 连接类型：pgsql / postgres / postgresql 等价，也可写完整连接类名
            'type' => env('DB_PGSQL_CONNECTION', 'pgsql'),
            'host' => env('DB_PGSQL_HOST', '127.0.0.1'),
            'port' => (int)env('DB_PGSQL_PORT', 5432),
            'username' => env('DB_PGSQL_USERNAME', 'postgres'),
            'password' => env('DB_PGSQL_PASSWORD', ''),
            'database' => env('DB_PGSQL_DATABASE', 'postgres'),
            // 默认 schema，连接后执行 SET search_path；表名可用 schema.table 覆盖
            'schema' => env('DB_PGSQL_SCHEMA', 'public'),
            // 兼容 MySQL 写法，utf8 / utf8mb4 / utf-8 会归一化为 UTF8
            'charset' => env('DB_PGSQL_CHARSET', 'utf8'),
            'dsn' => '',
            // PDO 属性数组，不是 libpq 连接参数
            'options' => [],
            // 其余 libpq 连接参数，原样拼进 DSN
            'pg_options' => [],
            // 是否支持事务保存点，默认开启
            'savepoints' => true,
            'prefix' => env('DB_PGSQL_PREFIX', ''),
            'retry_times' => 1,
            'pool' => [
                'min_active' => 1,
                'max_active' => 20,
                'wait_timeout' => 3.0,
                'heartbeat' => 60.0,
                'max_idle_time' => 60.0,
                'max_lifetime' => 0.0,
            ],
        ],
    ],
];
```

`DbManager` 读取 `database.*` 配置，`default` 决定默认连接名。

### PostgreSQL 连接

`type` 取 `pgsql`、`postgres`、`postgresql` 是等价的，连接类与查询构造器都会分别映射到 `PgsqlConnection` 与 `PgsqlBuilder`；也可以直接写完整的连接类名。

连接串由 `PgsqlConnection::parseDsn()` 生成，值统一用单引号包裹并转义反斜杠、单引号，因此密码、`application_name` 里的空格和引号不会破坏 DSN。补充 libpq 参数有两种写法：

```php
'pgsql' => [
    // 1) 常用参数直接写在顶层，会拼进 DSN
    'sslmode' => 'require',
    'application_name' => 'larmias-api',
    'connect_timeout' => 3,
    // 2) 其余参数放进 pg_options，同样原样拼进 DSN
    'pg_options' => ['options' => '-c search_path=reporting'],
],
```

- `options` 是 PDO 属性数组，不是 libpq 连接参数；写成字符串会抛 `RuntimeException`，并提示改用 `pg_options`。
- 配置了 `dsn` 时优先级最高，会直接作为连接串（需自带 `pgsql:` 前缀，例如 `pgsql:host=db;dbname=app`），跳过上面的拼装。
- `charset` 兼容 MySQL 写法：`utf8` / `utf8mb4` / `utf-8` 统一归一化为 `UTF8` 后执行 `SET NAMES`。
- `schema` 在连接后执行 `SET search_path TO <schema>`，让不带前缀的表名落到该 schema；同名表在不同 schema 下的表结构缓存互不复用。`schema` 置空时不接管 `search_path`，此时 `pg_options` 里的 `options=-c search_path=...` 才会生效。

::: tip 表名可以直接带 schema
`Db::table('reporting.orders')` 会生成 `"reporting"."orders"`，`getSchemaInfo()` 也会按该 schema 读取列信息。
:::

### 连接池参数

| 参数 | 说明 |
| --- | --- |
| `min_active` | 启动时预创建的连接数 |
| `max_active` | 连接池上限 |
| `wait_timeout` | 池满时等待空闲连接的秒数，超时抛 `PoolException` |
| `heartbeat` | 心跳检测间隔（秒），`0` 表示关闭；开启后会执行 `ping()` 清理失效/超龄连接 |
| `max_idle_time` | 空闲连接最大存活秒数 |
| `max_lifetime` | 连接最大生命周期秒数，`0` 表示不限制 |

::: warning 非协程环境只有单连接
连接池在非协程环境下会把 `min_active` / `max_active` 强制设为 `1`（见 `Larmias\Pool\Pool::initOptions()`），连接池相关参数仅在协程运行时有意义。
:::

::: tip PDO options 中同名属性以配置为准
`PDOConnection::getOptions()` 的合并顺序是「配置 options + 内置默认选项」，同名键以配置为准，因此可以覆盖内置的 `ATTR_STRINGIFY_FETCHES`、`ATTR_EMULATE_PREPARES` 等。内置的 `ATTR_ERRMODE => ERRMODE_EXCEPTION` 是连接层异常处理的前提，不建议覆盖。
:::

## 获取连接与查询入口

`Db` 门面（`Larmias\Database\Db`）的访问器是 `DbManagerInterface`。`Db::table()` 等在默认连接上新建一个查询：

```php
use Larmias\Database\Db;

// 默认连接（DbProxy）
$connection = Db::connection();

// 指定连接
$connection = Db::connection('sqlite');

// 查询构造器
$query = Db::table('users');

// 门面转发的事务
Db::transaction(function () {
    Db::table('users')->insert(['name' => 'John']);
});
```

如果需要在**指定连接**上使用查询构造器，从管理器实例化：

```php
use Larmias\Database\Contracts\DbManagerInterface;

/** @var DbManagerInterface $manager */
$manager = $container->get(DbManagerInterface::class);

$query = $manager->newQuery($manager->connection('sqlite'))->table('logs');
$modelQuery = $manager->newModelQuery($manager->connection('sqlite'));
```

::: danger 手动 new DbManager 必须设置事件调度器
`DbManager` 的构造签名为 `__construct(ContainerInterface $container, array $config = [])`。如果绕过容器手动创建，必须再调用 `setEventDispatcher()`，否则 `connection()` 会报错：

```php
$manager = new DbManager($container, $config);
$manager->setEventDispatcher($eventDispatcher);
```

正常使用服务提供者时无需关心，容器中已是配置好并缓存的管理器。
:::

## 查询构造器

查询方法分布在 `Larmias\Database\Query\BaseQuery` 与 `Query\Concerns\*`（`WhereQuery`、`JoinQuery`、`AggregateQuery`、`Transaction`）。链式调用后以 `get()` / `first()` / `paginate()` / `chunk()` 等终结。

### 表、别名与前缀

```php
Db::table('users');                       // 表名
Db::table('users u');                     // 别名（得到 ["users" => "u"]）
Db::table('users,posts');                 // 多表
Db::table(['users', 'posts']);            // 多表（数组）
Db::table(['users' => 'u']);              // 带别名
Db::table('users')->alias('u');           // 显式别名
Db::table('users')->alias(['users' => 'u', 'posts' => 'p']);

// name() 会拼接连接配置的表前缀
// prefix = 't_' 时，name('users') => t_users
Db::name('users');

// 子查询作为表
$sub = Db::table('users')->field('id,name')->buildSql(sub: true);
Db::table([$sub => 'u'])->get();
```

`name(string $name)` 只设置不带前缀的逻辑名并拼上前缀；`table()` 则按原样使用表名。模型同时支持 `$name`（逻辑名）与 `$table`（实际表名）。

### 字段选择

```php
Db::table('users')->field('id,name');                 // 逗号字符串
Db::table('users')->field(['id', 'name']);            // 数组
Db::table('users')->field(['id' => 'uid']);           // 别名
Db::table('users')->field('COUNT(*) AS total');       // 含特殊字符时自动转为原生表达式
Db::table('users')->fieldRaw('SUM(amount) AS total', []);
Db::table('users')->field(new \Larmias\Database\Entity\Expression('COUNT(*)', []));
Db::table('users')->distinct();
```

::: tip 是 field()，不是 select()
Larmias 使用 `field()` 选择字段，**没有** `select()`。多次调用会累加并去重字段。
:::

字段转义由 Builder 负责：MySQL 使用反引号、PostgreSQL 使用双引号，标识符必须是 `[A-Za-z_][A-Za-z0-9_]*`，非法标识符抛 `QueryException`。`field()` 收到含 `(`、引号或 `<` 的字符串时，会自动转成 `fieldRaw()` 原生表达式。

### 条件查询

```php
Db::table('users')->where('status', 1);
Db::table('users')->where('age', '>', 18);
Db::table('users')->orWhere('vip', 1);
Db::table('users')->where('status', '=', 1, 'OR');

// 数组条件：关联数组按等值，列表按三元组
Db::table('users')->where(['status' => 1, 'vip' => 1]);
Db::table('users')->where([['age', '>', 18], ['status', '=', 1]]);

// 原生条件
Db::table('users')->whereRaw('id > ? AND status = ?', [10, 1]);

// 判空 / 集合
Db::table('users')->whereNull('deleted');
Db::table('users')->whereNotNull('deleted');
Db::table('users')->whereIn('id', [1, 2, 3]);
Db::table('users')->whereNotIn('id', '4,5');       // 字符串会按逗号拆分
Db::table('users')->whereBetween('age', [18, 30]);
Db::table('users')->whereNotBetween('age', [18, 30]);
Db::table('users')->whereLike('name', 'john%');
Db::table('users')->whereNotLike('name', '%test%');

// 字段间比较，两参为 = 的简写
Db::table('users')->whereColumn('updated_at', '>', 'created_at');
Db::table('users')->whereColumn('users.id', 'posts.user_id');

// EXISTS 支持 SQL 字符串或查询闭包，不再需要无意义的前置字段参数
Db::table('users')->whereExists('SELECT 1 FROM orders WHERE orders.user_id = users.id');
Db::table('users')->whereNotExists(function ($q) {
    $q->table('orders')->whereColumn('orders.user_id', 'users.id');
});
Db::table('users')->whereExists(function ($q) {
    $q->table('orders')->whereColumn('orders.user_id', 'users.id');
}, 'OR');

// 嵌套条件（自动加括号）
Db::table('users')->whereClosure(function ($q) {
    $q->where('a', 1)->orWhere('b', 2);
});

// 条件成立时才追加
Db::table('users')->when($onlyVip, fn ($q) => $q->where('vip', 1));
Db::table('users')->when($onlyVip, fn ($q) => $q->where('vip', 1), fn ($q) => $q->where('vip', 0));
```

::: tip whereExists() 签名
`whereExists(mixed $value, string $logic = 'AND')` / `whereNotExists(mixed $value, string $logic = 'AND')`：`$value` 为 SQL 字符串或查询闭包，闭包的绑定参数会按顺序保留。空字符串、非法子查询和无效 logic 会提前抛 `QueryException`。旧的双参数字段写法已移除，升级时去掉无意义的字段参数。
:::

`whereNull()`、`whereNotNull()`、`whereIn()`、`whereNotIn()`、`whereBetween()`、`whereLike()` 等系列方法末尾都带 `$logic` 参数（`whereNull` 为第二个参数）；`whereColumn()` 的 `$logic` 是第四个参数。

::: tip 显式 null 与等值简写
- `where('id = 1')`：单参数原生条件
- `where('status', 1)`：等值简写
- `where('deleted', null)` / `where('deleted', '=', null)`：生成 `IS NULL`
- `where('deleted', '!=', null)` / `where('deleted', '<>', null)`：生成 `IS NOT NULL`
- `where(['deleted' => null])`：同样生成 `IS NULL`
- `whereNull()` / `whereNotNull()`：行为不变
:::

操作符白名单：`=`、`!=`、`<>`、`<`、`>`、`<=`、`>=`、`<=>`、`LIKE`、`NOT LIKE`、`IN`、`NOT IN`、`BETWEEN`、`NOT BETWEEN`、`NULL`、`IS NULL`、`NOT NULL`、`IS NOT NULL`、`EXISTS`、`NOT EXISTS`、`COLUMN`，非法操作符抛 `QueryException`。

::: tip 整数集合会内联
所有元素都是整数时（如 id 列表），`whereIn` 直接内联成 `IN (1,2,3)`，不产生绑定参数；包含字符串/浮点时仍走 `?` 绑定。
:::

::: tip 空集合与单值集合
`whereIn('id', [])` 会短路成 `1 = 0`，`whereNotIn('id', [])` 短路成 `1 = 1`；只有一个元素的集合会退化成 `=` / `<>`，`IN [null]` 会退化成 `IS NULL`。
:::

### 排序、分组与 HAVING

```php
Db::table('users')->orderBy('created_at', 'desc');
Db::table('users')->orderBy(['created_at', 'id'], 'desc'); // 多字段同一方向
Db::table('users')->orderBy('id');                          // 不带方向
Db::table('users')->orderByRaw('FIELD(id, 1, 2, 3)');
```

::: warning orderBy 字符串会被校验
`orderBy('id desc')` 只接受 `field` 或 `field ASC|DESC`（多个用逗号分隔，如 `'id desc, name asc'`）；函数、`CASE` 等表达式请用 `orderByRaw()`，否则抛 `Invalid identifier` / `Unsupported order direction`。
:::

```php
Db::table('users')->groupBy('status');
Db::table('users')->groupBy(['status', 'type']);
Db::table('users')->groupByRaw('DATE(created_at)');

// HAVING 是「原生表达式 + 绑定参数」，不是 where 式三元组
Db::table('users')->groupBy('status')->having('COUNT(*) > ?', [1]);
Db::table('users')->groupBy('status')->orHaving('SUM(amount) > ?', [100]);
```

::: warning having() 签名与 where() 不同
`having(string $expression, array $bindings = [])`。不要写成 `having('count >', 1)`——第二个参数必须是数组。`having()` 与 `orHaving()` 按调用顺序保存条件并据此输出，混合 AND / OR 时顺序不会改变。
:::

排序方向只接受 `ASC` / `DESC`（大小写不敏感），否则抛 `QueryException`。

### 限制、分页与分块

```php
Db::table('users')->offset(10)->limit(5);

// 第 2 页，每页 15 条（page 必须 >= 1）
Db::table('users')->page(2, 15);

// 分页器
$paginator = Db::table('users')->paginate(15);
$paginator = Db::table('users')->paginate(15, 'p', 2, ['simple' => true]);

// 分块处理，回调返回 false 可提前结束
Db::table('users')->chunk(100, function ($rows) {
    foreach ($rows as $row) {
        // ...
    }
});
```

`offset()` / `limit()` 负数会抛 `QueryException`；`page()` 要求页码与每页数量均大于 0。`limit(0)` 在读写操作中都表示读取或影响 0 行，未设置限制使用 `null`（不传 `limit()`），任何驱动都不会把 `LIMIT 0` 静默变成无限制。

::: tip 只传 offset 也能正确执行
`offset(10)` 不配 `limit()` 时，各驱动都会生成合法语句并保持绑定顺序：PostgreSQL 用 `LIMIT ALL OFFSET ?`，SQLite 用 `LIMIT -1 OFFSET ?`，MySQL 用官方推荐的超大行数 `LIMIT ?,18446744073709551615`。
:::

::: tip 带 limit / offset 的写入
PostgreSQL 使用 `ctid` 子查询、SQLite 使用 `rowid` 子查询实现带 `orderBy()` / `limit()` / `offset()` 的 `UPDATE` / `DELETE`；MySQL 单表写入直接使用 `ORDER BY` / `LIMIT` 语法（由数据库支持情况决定）。`limit(0)` 在三种驱动上都只影响 0 行。
:::

`paginate()` 签名：

```php
paginate(int $perPage = 25, string $pageName = 'page', ?int $page = null, array $config = [])
```

`$config` 支持 `query`（URL 额外参数）、`fragment`（URL 锚点）、`page_name`、`page`、`per_page`、`total`、`simple`。未显式传入 `page` 时从当前请求的 `$pageName` 查询参数读取。`simple=true` 时跳过 `count()` 总数统计。

`paginate()` 统计总数时会临时移除 `order` / `limit` / `offset` / `field` / `lock` / `with`，只发送聚合语句；行锁不会带到 `count()` 上（PostgreSQL 不允许行锁与聚合同用），统计结束后原查询状态会完整恢复。

分页器的渲染与更多配置见 [分页](/components/pagination)。

`chunk()` 签名 `chunk(int $count, callable $callback, string $column = 'id', string $order = 'asc')`，通过 `$column` 游标翻页，适合大表遍历；`$column` 建议用唯一且有序的列。

`chunk()` 不会修改调用方已有的 `orderBy()` / `limit()`。

```php
// 大表逐条遍历（分批取数，内存友好）
foreach (Db::table('users')->lazy(500) as $user) { ... }
foreach (Db::table('users')->cursor() as $user) { ... }

Db::table('users')->each(function ($user) {
    if ($user['blocked']) { return false; }   // 中断
});

User::query()->chunkById(500, function ($users) { ... });
```

### 存在性判断

```php
Db::table('users')->where('status', 1)->exists();       // bool
Db::table('users')->where('status', 1)->doesntExist();  // bool
User::query()->exists();
```

::: warning $model->exists() 与 User::query()->exists()
`$model->exists()` 返回模型是否已持久化（不查库）；`User::query()->exists()` 判断表中是否有满足条件的记录。`User::exists()` 不是有效的静态调用，会直接报错。
:::

### 聚合

```php
Db::table('users')->count();
Db::table('users')->count('id');
Db::table('users')->sum('amount');
Db::table('users')->min('age');
Db::table('users')->max('age');
Db::table('users')->avg('age');
```

`count()` 返回 `int`；`sum()` / `avg()` 返回 `float`；`min()` / `max()` 返回数据库原生值（`mixed`，便于 `min('created_at')` 这类时间/字符串列）。

带 `groupBy()` 的 `count()` 会自动包一层子查询统计分组数量。

::: tip 聚合 / 取值不会改变原查询
`count()`、`sum()`、`min()`、`max()`、`avg()`、`value()`、`pluck()`、`first()` 不会修改原查询，可以安全复用：

```php
$query = Db::table('users')->where('status', 1);
$total = $query->count();   // 3
$rows  = $query->get();     // 仍然是完整行，不会被 count 字段污染
```
:::

### 连接查询（JOIN）

```php
Db::table('users')
    ->join('profiles', 'users.id = profiles.user_id')
    ->get();

Db::table('users')->leftJoin('posts', ['users.id', 'posts.user_id']);
Db::table('users')->rightJoin('logs', ['users.id', 'logs.user_id']);
Db::table('users')->innerJoin('profiles', 'users.id = profiles.user_id');

// 表别名
Db::table('users')->alias('u')->join('profiles p', 'u.id = p.user_id');

// 闭包式 JOIN：on/orOn/where/orWhere
Db::table('users')->alias('u')->join('profiles p', function ($join) {
    $join->on('u.id', '=', 'p.user_id')
        ->orOn('u.id', '=', 'p.id')
        ->where('p.status', 1);
});
```

`join()` 条件支持字符串、`[左字段, 右字段]` 简写、闭包。JOIN 类型白名单：`INNER`、`LEFT`、`RIGHT`、`FULL`、`CROSS`、`LEFT OUTER`、`RIGHT OUTER`、`FULL OUTER`。

### UNION、锁、索引与注释

```php
Db::table('a')->union(fn ($q) => $q->table('b')->where('status', 1));
// 闭包子查询不会加括号（SQLite 等方言不支持 UNION ( SELECT ... )）
Db::table('a')->unionAll('SELECT * FROM b');

Db::table('users')->where('id', 1)->lockForUpdate(); // 排他行锁
Db::table('users')->where('id', 1)->sharedLock();    // 共享行锁

Db::table('users')->forceIndex('idx_name');          // 仅 MySQL 生效
Db::table('users')->comment('user list');            // 输出 /* user list */
```

各方言行为：

| 能力 | MySQL | SQLite | PostgreSQL |
| --- | --- | --- | --- |
| `lockForUpdate()` | `FOR UPDATE` | 忽略 | `FOR UPDATE` |
| `sharedLock()` | `LOCK IN SHARE MODE` | 忽略 | `FOR SHARE` |
| `forceIndex()` | `FORCE INDEX ( ... )` | 忽略 | 忽略 |
| `comment()` | `/* ... */` | `/* ... */` | `/* ... */` |

::: warning PostgreSQL 行锁不能与聚合、分组等一起用
`PgsqlBuilder` 在生成语句前会校验：`lockForUpdate()` / `sharedLock()` 与 `GROUP BY`、`HAVING`、`UNION`、`DISTINCT`、聚合或窗口函数同时出现时抛 `QueryException`，而不是生成数据库必然拒绝的语句。`paginate()` 的统计语句已自动去锁，无需手动处理。
:::

### 增删改

```php
// 新增
Db::table('users')->insert(['name' => 'John', 'status' => 1]);          // int 影响行数
Db::table('users')->insertGetId(['name' => 'John']);                    // ?string 新主键
Db::table('users')->insertAll([                                         // 批量新增
    ['name' => 'A', 'status' => 1],
    ['name' => 'B', 'status' => 1],
]);

// 更新（必须带条件）
Db::table('users')->where('id', 1)->update(['name' => 'Jane']);
Db::table('users')->where('id', 1)->incr('login_count')->update();            // +1
Db::table('users')->where('id', 1)->decr('login_count', 5)->update();         // -5
Db::table('users')->where('id', 1)->incr('balance', 10.5)->update();          // 自增时 update() 可不传数据
Db::table('users')->where('id', 1)->data(['name' => 'Jane'])->incr('points', 2)->update();

// 删除（必须带条件）
Db::table('users')->where('id', 1)->delete();
Db::table('users')->whereIn('id', [1, 2])->delete();
```

::: danger update() / delete() 不带条件会抛异常
Builder 按解析后的 WHERE 判断，为空时抛 `QueryException('Update condition cannot be empty')` 或 `Delete condition cannot be empty`，避免误伤全表。即使传了 `where` 结构、但其中条件解析后为空（例如闭包内没有任何条件），同样会抛；三种方言行为一致。
:::

`insertAll()` 以第一行的键作为列集合，后续行按键名对齐取值（键顺序可以不同），但字段集合必须完全一致；缺失字段、多余字段、空行、非数组行以及空数据会在执行 SQL 前抛 `QueryException`，消息包含行号；`incr()` / `decr()` 的步长支持浮点数。

::: tip PostgreSQL：insertGetId() 走 RETURNING
`PgsqlConnection` 不使用 `lastInsertId()`，而是给 `INSERT` 追加 `RETURNING <primary_key>`，因此返回值一定是本次写入的主键。`primary_key` 默认是 `id`，主键列名不同时必须显式指定：

```php
Db::table('users')->insertGetId(['name' => 'John']);                           // RETURNING "id"
Db::table('users')->setPrimaryKey('user_id')->insertGetId(['name' => 'Jane']); // RETURNING "user_id"
```

没有 `RETURNING` 的普通 `INSERT`（例如直接调用 `Db::connection()->execute()`）不会返回主键，`getInsertId()` 为 `null`，而不是会话里上一次的序列值。
:::

::: tip PostgreSQL：显式写入主键会自动同步序列
`insert()` / `insertAll()` / `insertGetId()` 的数据里带主键时（数据迁移、指定 id 导入等），会执行一次 `setval(pg_get_serial_sequence(...))`，把序列推进到不小于当前最大主键的位置，避免后续自增写入主键冲突：

```php
Db::table('users')->insertGetId(['id' => 500, 'name' => 'explicit']); // 500
Db::table('users')->insertGetId(['name' => 'generated']);             // 501
```

序列只会前进不会回退；`setval` 不受事务回滚影响，事务回滚后可能留下空洞。主键不是序列列（如 UUID、字符串主键）或当前账号没有该序列的 `UPDATE` 权限时会自动跳过同步。
:::

::: warning PostgreSQL：update() / delete() 的限制
- 带 `join`、`limit` 或 `offset` 时通过 `ctid` 子查询实现；分区表下 `ctid` 可能在不同分区重复，需谨慎。
- 不能与 `lock()` 同用，会抛 `QueryException`。
- 不支持多表 `UPDATE` / `DELETE`，会抛 `QueryException`。
- `orderBy()` 在走 `ctid` 子查询时生效（排序作用在子查询上）；不带 `join` / `limit` / `offset` 的普通 `UPDATE` / `DELETE` 没有 `ORDER BY` 语法，`orderBy()` 会被忽略且不报错，需要有序处理时请显式加 `limit` 或改用主键列表。
:::

::: warning MySQL / SQLite：带 JOIN 的写入
- MySQL 多表更新生成 `UPDATE table JOIN ... SET ... WHERE ...`，多表删除生成 `DELETE target FROM table JOIN ... WHERE ...`（`target` 为主表别名或表名），参数绑定顺序与占位符顺序一致；多表写入不支持 `ORDER BY` / `LIMIT`。
- SQLite 不支持带 JOIN 的 `UPDATE` / `DELETE`，会直接抛 `QueryException`；单表带 `ORDER BY` / `LIMIT` / `OFFSET` 的写入通过 `rowid` 子查询实现。
:::

### 原生 SQL、表达式与游标

```php
// 查询返回数组
$rows = Db::table('users')->query('SELECT * FROM users WHERE id = ?', [1]);

// 执行返回影响行数
$count = Db::table('users')->execute('UPDATE users SET status = ?', [1]);

// 表达式对象，可用于 field / where / orderBy / groupBy / having
$expr = Db::table('users')->raw('COUNT(*)', []);

// 游标（逐行产出 ExecuteResult）
$connection = Db::connection();
foreach ($connection->cursor('SELECT * FROM users', []) as $result) {
    $row = $result->getResultSet();
}

// MySQL 非缓冲游标
foreach ($connection->cursor('SELECT * FROM users', [], ['unbuffered' => true]) as $result) {
    // ...
}
```

`cursor()` 返回 `Generator<ExecuteResult>`，逐行 `fetch`，适合大结果集。由于生成器是惰性的，在连接池/协程环境中应在连接归还前迭代完成。

### 调试：构建 SQL

```php
$sql = Db::table('users')->field('id,name')->where('id', 1)->buildSql();
// SELECT `id`,`name` FROM `users` WHERE `id` = 1

$sub = Db::table('users')->buildSql(sub: true); // 带括号，可作子查询

$prepare = Db::table('users')->where('id', 1)->buildPrepare(); // 保留 ? 占位符
$prepare->getSql();      // SELECT * FROM `users` WHERE `id` = ?
$prepare->getBindings(); // [1]
```

`buildSql(int $buildType = QueryInterface::BUILD_SQL_SELECT, bool $sub = false)` 支持 `BUILD_SQL_INSERT`、`BUILD_SQL_BATCH_INSERT`、`BUILD_SQL_DELETE`、`BUILD_SQL_UPDATE`。它把绑定值内联后返回字符串，不会执行。`buildPrepare(int $buildType = QueryInterface::BUILD_SQL_SELECT)` 返回 `SqlPrepareInterface`，保留占位符与绑定值，适合自行交给 PDO 预处理或做二次加工。

::: tip 闭包子查询保留占位符
`where('id', 'IN', fn ($q) => ...)`、`union(fn ($q) => ...)` 这类闭包子查询的 `?` 占位符会保留，绑定按顺序合并进主查询。需要把子查询当字符串用（例如作为派生表）时，用 `buildSql(sub: true)`。
:::

### 事务

```php
Db::beginTransaction();
try {
    Db::table('users')->insert(['name' => 'John']);
    Db::commit();
} catch (\Throwable $e) {
    Db::rollback(); // 方法名是小写 b
    throw $e;
}

// 闭包事务：异常自动回滚，正常自动提交
$result = Db::transaction(function () {
    return Db::table('users')->insert(['name' => 'John']);
});
```

同一个 `DbProxy` 在协程上下文中通过 Context 复用连接，事务期间查询会落在同一物理连接上。嵌套事务通过数据库 SAVEPOINT 实现：第一层执行 `BEGIN`，后续每层创建 `SAVEPOINT savepoint_N`，内层提交释放保存点，内层回滚只回滚到对应保存点：

```php
Db::beginTransaction();          // BEGIN
Db::table('users')->insert(['name' => 'outer']);

Db::beginTransaction();          // SAVEPOINT savepoint_1
Db::table('users')->insert(['name' => 'inner']);
Db::rollback();                  // ROLLBACK TO SAVEPOINT savepoint_1

Db::commit();                    // COMMIT，outer 生效、inner 不生效
```

支持情况：

| 驱动 | 保存点 |
| --- | --- |
| MySQL（InnoDB） | 支持 |
| SQLite | 支持 |
| PostgreSQL | 支持 |

`ConnectionInterface::supportsSavepoints()` 可查询当前连接是否支持保存点，`Connection` 默认返回 `false`，`PDOConnection` 默认返回 `true`。自定义连接类若直接实现 `ConnectionInterface`，需要一并实现该方法（返回 `false` 即走下面的关闭保存点语义）。可通过连接配置关闭：

```php
'pgsql' => [
    // ...
    'savepoints' => false,
],
```

关闭保存点或使用不支持保存点的自定义连接时：内层 `commit()` 只减少计数；内层 `rollback()` 无法单独撤销，会把整条事务标记为只能回滚，最外层 `commit()` 改为整体回滚并抛出 `TransactionException`（消息包含 `savepoints are disabled`），最外层 `rollback()` 正常整体回滚。

`commit()` / `rollback()` 在计数为 0 或连接已不在事务中时会抛 `TransactionException`；没有开启事务就调用时，`DbProxy` 从 Context 取不到事务对象，会抛 `TransactionException('Transaction not started')`，请确保成对调用。保存点语句本身失败时（例如服务端已经回滚了整个事务、保存点不存在）同样抛 `TransactionException`，消息以 `Transaction savepoint failed` 开头，原始的 PDO 错误在 `getPrevious()` 中，该连接会被关闭并从连接池中替换。

协程内还有一层兜底：协程结束时事务仍未提交或回滚（业务异常中断、协程被取消等），框架会自动回滚该事务的全部嵌套层级并归还连接，已注册的 `afterCommit` 回调会执行其回滚分支，不会泄漏连接池名额。这层兜底依赖 `CoroutineInterface::defer()`，非协程环境没有；`transaction()` 闭包仍是推荐写法。

::: warning MySQL 隐式提交
MySQL 在事务中执行 DDL 会隐式提交当前事务，已有保存点全部失效，DDL 之前写入的数据不会回滚。此后事务内的第一条语句会抛 `TransactionException('Transaction is no longer active')`；再调用 `commit()` / `rollback()` 会抛 `TransactionException('Transaction committed or rolled back')` 并释放该事务，之后连接可以正常使用并重新开启事务。需要 DDL 时请放在事务外。
:::

::: tip PostgreSQL 的 DDL 参与事务
PostgreSQL 没有隐式提交，事务内执行 DDL 会随事务一起提交或回滚，连接层的事务层级不会失效。但 DDL 执行失败会让当前事务进入 aborted 状态，后续语句需先整体回滚或回滚到保存点才能继续。
:::

## 模型

模型位于 `Larmias\Database\Model`，`Larmias\Database\Model` 是抽象基类，内置 `Attribute`、`Conversion`、`AutoWriteData`、`RelationShip`、`ModelEvent` 能力。

### 定义模型

```php
use Larmias\Database\Model;
use Larmias\Database\Model\Concerns\SoftDelete;

class User extends Model
{
    // 实际表名（原样使用，不自动加前缀）
    protected ?string $table = 'users';

    // 逻辑名：默认类名 User；会影响 name(prefix) 建表与默认关联外键
    protected ?string $name = 'user';

    protected string $primaryKey = 'id';
    protected bool $incrementing = true;
    protected ?string $connection = 'mysql';  // 连接名，null 用默认连接

    // 字段类型转换（不是 $casts）
    protected array $cast = [
        'is_active' => 'boolean',
        'info' => 'json',
        'birthday' => 'date:Y-m-d',
        'role' => \App\Enums\Role::class,
    ];

    protected array $fillable = [];            // 可写字段白名单
    protected array $guarded = ['status'];     // 不可写字段黑名单
    protected array $readonly = ['created_at'];// 已存在记录中不可修改的字段
    protected array $mapping = ['nick' => 'nickname']; // 属性名 => 数据表字段
    protected array $hidden = ['password'];
    protected array $visible = [];
    protected array $append = [];

    // 自动时间戳
    protected bool $autoWriteTimestamp = true;
    protected ?string $createTimeField = 'create_time';
    protected ?string $updateTimeField = 'update_time';

    // 初始化钩子
    public function initialize(): void
    {
    }

    // 访问器 / 修改器
    public function getIntegralAttr(mixed $value, string $name): int
    {
        return (int)$value;
    }

    public function setPasswordAttr(string $value, string $name): string
    {
        return password_hash($value, PASSWORD_DEFAULT);
    }
}
```

`$name` 与 `$table` 的区别：

- `$name` 默认取类名（不含命名空间），用于 `Query::name()` 拼接表前缀，也用于 `hasOne/hasMany` 的默认外键推导（`snake($name)_id`）。
- `$table` 一旦设置，会在 `newQuery()` 中覆盖表名，按原样使用。
- 如果表有前缀（如 `t_user`），通常设置 `$name = 'user'` 让前缀生效，或直接把 `$table` 写完整表名。

### 实例化与写入

```php
// make()：原样填充数据，不触发修改器/类型转换
$user = User::make(['name' => 'John']);

// create()：new + save，触发修改器、字段过滤、类型转换与模型事件
$user = User::create(['name' => 'John', 'password' => '123456']);

// save()：新增或更新，返回 bool
$user = new User();
$user->save(['name' => 'John']);   // 新增
$user->save(['name' => 'Jane']);   // 更新（只更新发生变化的数据）

// 查询构造器写入：不触发模型事件与修改器，但会做字段过滤与类型转换
User::insert(['name' => 'John']);
User::insertGetId(['name' => 'John']);
User::insertAll([['name' => 'A'], ['name' => 'B']]);
User::where('id', 1)->update(['name' => 'Jane']);

// 删除
$user->delete();                    // 实例删除，返回 bool
User::destroy(1);                   // 按主键删除
User::destroy([1, 2, 3]);
User::destroy('1,2,3');
User::destroy(fn ($q) => $q->where('status', 0));
```

::: tip make/create/insert 的差异
- `make()` / `new Model($data)` 走 `fill(..., raw: true)`，数据原样进入，不执行 `setXxxAttr`。
- `create()` / `save()` 走 `setAttributes()`，执行修改器，再在写库前做字段过滤、类型转换、自动时间戳，并派发模型事件。
- `Model::insert()` / `insertAll()` / `update()` 走查询构造器，会执行字段过滤、类型转换和自动时间戳，但**不执行修改器、不派发模型事件**。需要修改器时用 `create()` / `save()`。
:::

::: tip PostgreSQL 主键与自增
模型的 `$primaryKey`（默认 `id`）会透传给查询构造器，PostgreSQL 下 `save()` / `insertGetId()` 的 `RETURNING` 用的就是这个主键，主键列名不同时改 `$primaryKey` 即可。`$incrementing = false` 时走 `generateUniqueId()` + 普通 `insert()`，序列同步会自动跳过（没有序列可同步）。
:::

实例状态相关方法：

```php
$user->isExists();          // 当前模型是否对应一条已存在记录
$user->setExists(false);       // 手动修改存在标记
$user->getData();           // 当前数据
$user->getOrigin();         // 原始数据（用于计算变更）
$user->getPrimaryValue();
$user->refreshOrigin();
```

`save()` 更新时只写入发生变化的字段；没有变化时直接返回 `true`。

### 查询

```php
$user  = User::find(1);                       // ?Model
$user  = User::findOrFail(1);                 // Model，未找到抛 ResourceNotFoundException
$user  = User::query()->where('status', 1)->first(); // ?Model
$user  = User::query()->where('status', 1)->firstOrFail();
$users = User::query()->where('status', 1)->get();    // Model\Collection
$name  = User::where('id', 1)->value('name');
$names = User::where('status', 1)->pluck('name');     // Model\Collection
$names = User::where('status', 1)->pluck('name', 'id');// 以 id 为键
```

`Model::query()` 返回 `Larmias\Database\Model\Query`；`get()` / `first()` / `find()` 返回模型或模型集合，`insert` / `update` / `delete` 返回影响行数。

模型支持静态或实例方式直接调用查询方法，所以 `User::where(...)`、`User::orderBy(...)`、`$user->incr(...)` 都可用。

### 字段过滤

字段是否可写由 `isFillable()` 决定：

1. 若 `$fillable` 非空，只允许其中的字段；
2. 若字段在 `$guarded` 中，禁止写入；
3. 若模型已从数据表加载 schema（服务提供者会自动注入），则只允许真实存在的列；
4. `$readonly` 中的字段在 `isExists()` 为真时禁止修改。

```php
class User extends Model
{
    protected array $fillable = ['name', 'email'];
    protected array $guarded  = ['status'];
    protected array $readonly = ['created_at'];
}
```

::: warning 服务提供者会注入表结构
`DatabaseServiceProvider::boot()` 注册了 `Model::maker()`，在模型实例化时调用 `getConnection()->getSchemaInfo($table)` 并把字段类型注入 `$schema`。因此：

- 非数据表字段不会被写入（写库时过滤，但仍保留在模型数据里）；
- 整数/浮点/布尔列即使不写 `$cast` 也会按 schema 自动转换，时间列会返回 `Moment` 对象；
- 表不存在或数据库不可用时，实例化模型会直接失败。
:::

### 属性、访问器与修改器

```php
$user->name = 'John';          // __set → setAttribute
$name = $user->name;           // __get → getAttribute
isset($user->name);            // __isset
unset($user->name);            // __unset
$user['name'] = 'John';        // ArrayAccess（ModelInterface 继承 ArrayAccess）
echo $user['name'];
```

- 读取：先查 `$get` 缓存 → `get{Studly}Attr($value, $name)` → 类型转换。
- 写入：`set{Studly}Attr($value, $name)` → 写回 `$data`。
- `$mapping` 在读写前把属性名映射为数据表字段名。
- `getAttribute($name, true)` 对不存在的属性抛 `InvalidArgumentException`；传 `false` 返回 `null`。
- 关联属性也通过 `getAttribute()` 解析：`$user->userInfo`。

### 类型转换

`$cast` 键为字段名，值为类型字符串，支持带参数：

| 类型 | 读取 | 写入 |
| --- | --- | --- |
| `string` / `bigint` | `(string)` | `(string)` |
| `int` / `integer` | `(int)` | `(int)` |
| `real` / `float` / `double` | `(float)` | `(float)` |
| `real:2` / `float:2` | 保留 2 位小数 | 保留 2 位小数 |
| `bool` / `boolean` | `(bool)` | `1` / `0` |
| `array` / `json` | JSON 解码为数组 | JSON 编码 |
| `object` | JSON 解码为对象 | JSON 编码（`JSON_FORCE_OBJECT`） |
| `date` / `date:Y-m-d` | `Moment` 对象（按 `Y-m-d` 序列化） | 格式化为 `Y-m-d` |
| `datetime` / `datetime:Y-m-d` | `Moment` 对象（按指定格式序列化） | 格式化为指定格式 |
| `timestamp` | `Moment` 对象 | 格式化为 `Y-m-d H:i:s` |
| 枚举类名 | `Enum::from()` | `->value` |
| `CastAttributeInterface` 实现类 | 静态 `get($model, $value)` | 静态 `set($model, $value)` |
| `Castable` 实现类 | — | `$value->castValue()` |

```php
protected array $cast = [
    'integral' => 'int',
    'balance'  => 'float:3',
    'is_active'=> 'boolean',
    'info'     => 'json',
    'birthday' => 'date:Y-m-d',
    'role'     => Role::class,
];
```

::: tip 时间类型的格式参数可以包含冒号
时间类型按**第一个** `:` 切分，`datetime:Y-m-d H:i:s` 的 `Y-m-d H:i:s` 会完整作为格式。其他类型仍按 `:` / `,` 解析多个参数（如 `float:2`）。
:::

`schema` 提供兜底类型（`int/float/bool/string/timestamp/datetime/date`），`$cast` 优先。JSON 列在 schema 中被识别为 `string`，需要显式声明 `json`。

### 时间字段

时间列读取时自动包装为 `Larmias\Support\Time\Moment`（实现 `Larmias\Support\Time\Contracts\TimeInterface`，同时满足 `Stringable` / `JsonSerializable` / `Castable`），写入时自动转回数据库标量，不需要为每个字段写访问器。

```php
use Larmias\Support\Time\Moment;

$user = User::find(1);

$user->create_time;                     // Moment 对象
$user->create_time->format('m/d');      // 03/04
$user->create_time->addDays(1);         // 原地修改
$user->create_time->isBefore(Moment::now());  // 比较
$user->create_time->diffInDays(Moment::now());

$user->create_time = Moment::now();                       // 对象
$user->update_time = new \DateTime('2024-01-02 03:04:05'); // 原生时间对象
$user->expire_at   = 1704164645;                          // 时间戳
$user->birthday    = '2024-01-02';                        // 字符串
```

**字段判定顺序**：

1. `$cast` 显式声明 —— 声明成非时间类型（如 `int`）会直接阻止时间判定
2. `$schema` 表结构推导 —— MySQL 的 `date` / `datetime` / `timestamp` 直接命中；PostgreSQL 的 `timestamp` / `date` 同样命中（`jsonb` / `text` / `uuid` 推导为 `string`）；SQLite 的 `TEXT` 列只能推导为 `string`
3. `$timeFields` 显式列表
4. `$timeFieldPatterns` 名称通配 —— 默认 `['*_at', '*_time', 'deleted']`

表结构明确为其他类型（`int` / `bool` / `float`）时不会因为字段名被当成时间；只有 `string`（含 SQLite `TEXT`、JSON）才会继续走名称匹配。

```php
class User extends Model
{
    // SQLite TEXT 列无法推导，可显式声明（$cast 也可）
    protected array $timeFields = ['published'];

    protected bool $timeObjectCast = true;          // 读取是否返回对象
    protected string $timeClass = Moment::class;    // 自定义实现需实现 TimeInterface
    protected ?string $dateFormat = 'Y-m-d H:i:s';  // datetime / timestamp 格式
    protected string $dateOnlyFormat = 'Y-m-d';     // date 格式
}
```

也提供链式方法：`timeObjectCast(false)`、`dateFormat('Y/m/d')`、`timeFields(['published'], true)`。

::: tip 属性是对象，输出是字符串
`toArray()` / `toJson()` / `(string)$model` 会把时间对象归一化为字符串，接口响应结构不变。只想拿字符串时可以 `$model->timeObjectCast(false)`，该模型所有时间字段都退回字符串。
:::

::: warning 就地修改不会写回数据库
`$data` 里始终存标量，`$get` 只缓存读取结果。`$user->create_time->addDays(1)` 只改了缓存，`save()` 不会更新。要落库必须赋值回写：

```php
$user->create_time = $user->create_time->addDays(1);
```
:::

### 输出与序列化

```php
$user->toArray();
$user->toJson();           // JSON_UNESCAPED_UNICODE
(string)$user;             // __toString → toJson()
json_encode($user);        // JsonSerializable

$user->hidden(['password']);
$user->visible(['id', 'name']);
$user->append(['full_name']);        // 追加访问器
$user->convertNameType(1);           // 1 下划线 / 2 小驼峰 / 3 大驼峰
$user->mapping(['nick' => 'nickname']);
```

`toArray()` 只遍历 `$data` 中的字段，`$append` 会通过 `getAttribute()` 追加（可以是访问器或关联）。`hidden` / `visible` / `append` / `mapping` 都支持第二个 `$merge` 参数。

::: tip 懒加载关联不会自动出现在 toArray() 中
通过 `$user->userInfo` 懒加载的关联只写入属性缓存，不会进入 `$data`；`with()` 预载入的关联会随 `toArray()` 输出。需要输出懒加载关联时请用 `with()`，或把关联名加入 `$append`。
:::

`convertNameType` 常量：`Str::CONVERT_SNAKE = 1`、`Str::CONVERT_CAMEL = 2`、`Str::CONVERT_STUDLY = 3`。

### 自动时间戳

默认开启，写入时自动维护 `create_time` / `update_time`：

```php
protected bool $autoWriteTimestamp = true;
protected ?string $createTimeField = 'create_time';
protected ?string $updateTimeField = 'update_time';
protected ?string $autoWriteTimestampFieldType = null; // 兜底类型 datetime/date/int
```

写入类型优先取该字段的 `$cast` / schema 类型：

- `datetime` / `timestamp` → `Y-m-d H:i:s`
- `date` → `Y-m-d`
- `int` / `integer` → Unix 时间戳

::: warning 字段不存在或类型无法识别会报错
自动时间戳会把 `create_time` / `update_time` 直接加入 INSERT/UPDATE 数据。若表里没有这两个字段，请设置 `$autoWriteTimestamp = false` 或改名；若字段类型（schema + cast）不是上述类型，`getTimestamp()` 会抛 `RuntimeException`。
:::

### 模型集合

`Model\Query::get()` 返回 `Larmias\Database\Model\Collection`，除通用集合方法外还提供批量操作：

```php
$users = User::where('status', 1)->get();

$users->update(['status' => 0]);   // 逐条 save
$users->delete();                  // 逐条 delete
$users->hidden(['password']);
$users->visible(['id', 'name']);
$users->append(['full_name']);
$users->mapping(['nick' => 'nickname']);
$users->convertNameType(2);
```

### 关联

关联方法定义在 `Model\Concerns\RelationShip`，返回值均为 `Model\Relations\*` 关联对象。关联对象本身是查询构造器，可继续链式调用 `where()` / `orderBy()` / `field()`；用**属性**访问得到模型或集合（`$user->messages`），用**方法**访问得到关联对象（`$user->messages()`）。

支持的关联：

| 方法 | 关系 | 属性读取结果 |
| --- | --- | --- |
| `hasOne()` | 一对一 | `?Model` |
| `belongsTo()` | 反向一对一 | `?Model` |
| `hasMany()` | 一对多 | `Model\Collection` |
| `belongsToMany()` | 多对多 | `Model\Collection` |
| `hasOneThrough()` | 远程一对一 | `?Model` |
| `hasManyThrough()` | 远程一对多 | `Model\Collection` |
| `morphOne()` | 多态一对一 | `?Model` |
| `morphMany()` | 多态一对多 | `Model\Collection` |
| `morphTo()` | 多态反向 | `?Model` |
| `morphToMany()` / `morphedByMany()` | 多态多对多（正向 / 反向） | `Model\Collection` |

::: tip 键名建议显式声明
各关联按约定推导外键与本地键（见下文各节），但推导依赖 `$name` 与类名，可能与实际表结构不符，建议显式传入。
:::

#### 一对一（hasOne）

```php
public function hasOne(string $modelClass, string $foreignKey = '', string $localKey = ''): HasOne;
```

默认外键 `snake($this->name)_id`，本地键为当前模型主键。

```php
class User extends Model
{
    public function userInfo(): HasOne
    {
        return $this->hasOne(UserInfo::class, 'user_id', 'id');
    }
}

$user = User::find(1);
$info = $user->userInfo;                                   // ?Model，无匹配返回 null
$info = $user->userInfo()->where('status', 1)->first();    // 关联对象可继续链式
$info = $user->userInfo()->save(['age' => 18]);            // 写入关联记录并自动填充外键，返回模型或 null
$info = $user->userInfo()->create(['age' => 18]);          // save() 的别名
```

#### 反向一对一（belongsTo）

```php
public function belongsTo(string $modelClass, string $foreignKey = '', string $localKey = ''): BelongsTo;
```

默认外键 `snake(关联模型类名)_id`，本地键为关联模型主键。外键在**当前模型**的表上。

```php
class UserInfo extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}

$info = UserInfo::find(1);
$user = $info->user;                   // ?Model，按 $info->user_id 查找
$info->user()->associate($user);       // 把关联模型主键写入 $info->user_id
$info->save();                         // associate() 只改属性，需保存才落库
$info->user()->dissociate();           // 外键置 null
```

#### 一对多（hasMany）

```php
public function hasMany(string $modelClass, string $foreignKey = '', string $localKey = ''): HasMany;
```

默认外键 `snake($this->name)_id`，本地键为当前模型主键。

```php
class User extends Model
{
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'user_id', 'id');
    }
}

$user = User::find(1);
$messages = $user->messages;                                   // Model\Collection，无匹配为空集合
$messages = $user->messages()->where('is_read', 0)->orderBy('id', 'desc')->get();

$user->messages()->save(['content' => 'hello']);               // 写入一条，返回 ?Model
$user->messages()->saveMany([['content' => 'a'], ['content' => 'b']]); // 批量写入，返回 Model[]
$user->messages()->createMany([['content' => 'c']]);           // saveMany() 的别名
```

#### 多对多（belongsToMany）

```php
public function belongsToMany(string $modelClass, string $middleClass, string $foreignKey = '', string $localKey = ''): BelongsToMany;
```

`$foreignKey` 是中间表指向关联模型的外键，默认 `snake(关联模型类名)_id`；`$localKey` 是中间表指向当前模型的外键，默认 `snake($this->name)_id`。`$middleClass` 可以是中间表名，也可以是继承 `Pivot` 的模型类；未找到类时按表名创建 `Pivot`，默认关闭自动时间戳。

```php
class User extends Model
{
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_role', 'role_id', 'user_id');
    }
}

$user = User::find(1);
$roles = $user->roles;                  // Model\Collection
$role = $user->roles()->first();
```

**中间表字段**：默认读取 `foreignKey` / `localKey` 两列，其他列需显式声明；挂在 `pivot`（或 `as()` 名字）关联上，`toArray()` 一并输出。

```php
public function roles(): BelongsToMany
{
    return $this->belongsToMany(Role::class, 'user_role', 'role_id', 'user_id')
        ->withPivot('level')          // 追加读取的中间表字段
        ->wherePivot('level', 1)      // 中间表过滤条件
        ->as('membership');           // 自定义中间表关联名
}

$user->roles()->withPivot('created_at')->get();   // 也可链式追加
$roles = $user->roles()->get();
$roles[0]->membership->user_id;                  // 中间表外键
$roles[0]->membership->level;                    // as() 指定后的名字
```

**写入中间表**：

```php
$user->roles()->attach(1, ['level' => 9]);        // 成功写入一条返回 Pivot，零条返回 []
$user->roles()->attach([1, 2, 3]);                // 写入一条返回 Pivot，其他情况返回数组
$user->roles()->save([1, 2, 3]);                  // attach() 的别名
$user->roles()->attach(['name' => 'x']);          // 传关联数组会先创建关联模型再附加
$user->roles()->attachIfNotExists([1, 2]);        // 已存在的跳过
$user->roles()->attached(1);                      // 查询中间表记录，返回 ?Pivot
$user->roles()->detach([1, 2]);                   // 只删中间表，返回影响行数
$user->roles()->detach([1, 2], true);             // 同时删除关联模型（destroy）
$user->roles()->detach();                         // 清空当前模型的全部关联

$user->roles()->sync([1, 3, 5]);                         // 差异增删，返回 attached/detached/updated
$user->roles()->sync([1 => ['level' => 9], 3]);          // 已存在的记录会更新中间表字段
$user->roles()->syncWithoutDetaching([1, 2, 3]);         // 只附加不解除
$user->roles()->toggle([2, 3]);                          // 存在则解除、不存在则附加
```

::: tip 中间表别名是每个关联独立的
多对多关联的中间表在 SQL 里使用唯一别名（`pivot_1`、`pivot_2`…），因此嵌套链里出现多个多对多、或同一查询里 join 多个多对多都不会互相遮蔽。模型上用到的关联名仍是 `pivot`（或 `as()` 指定的名字）。
:::

#### 远程一对一（hasOneThrough）

```php
public function hasOneThrough(
    string $modelClass,         // 关联模型
    string $throughClass,       // 中间模型
    string $firstKey = '',      // 中间表指向父模型的外键
    string $secondKey = '',     // 关联表指向中间模型的外键
    string $localKey = '',      // 父模型本地键
    string $secondLocalKey = '' // 中间模型本地键
): HasOneThrough;
```

默认 `firstKey` 为 `snake($this->name)_id`、`secondKey` 为 `snake(中间模型类名)_id`，两个本地键默认取各自模型主键。

```php
class Country extends Model
{
    public function governor(): HasOneThrough
    {
        // users.country_id = countries.id；users.id = governors.user_id
        return $this->hasOneThrough(Governor::class, User::class, 'country_id', 'user_id', 'id', 'id');
    }
}

$country = Country::find(1);
$governor = $country->governor;                            // ?Model
$governor = $country->governor()->where('active', 1)->first();
Country::with('governor')->get();                          // 预载入
```

#### 远程一对多（hasManyThrough）

参数与 `hasOneThrough()` 一致，返回 `HasManyThrough`，读取结果为集合。父模型 → 中间模型 → 关联模型，用于"查某国家所有用户的所有文章"这类两级跳：

```php
class Country extends Model
{
    public function posts(): HasManyThrough
    {
        return $this->hasManyThrough(Post::class, User::class, 'country_id', 'user_id', 'id', 'id');
    }
}

$country = Country::find(1);
$posts = $country->posts;                                  // Model\Collection
$posts = $country->posts()->where('title', 'x')->get();    // 继续链式
Country::with('posts')->get();                             // 预载入
Country::has('posts')->get();                              // EXISTS
Country::withCount('posts')->get();                        // posts_count
```

::: tip 远程关联的回填字段
远程关联预载入需要一个内部字段把结果回填到父模型，该字段不会出现在 `toArray()` 里。
:::

#### 多态一对一（morphOne）

```php
public function morphOne(
    string $modelClass,
    string $name,
    string $typeField = '',
    string $idField = '',
    string $localKey = ''
): MorphOne;
```

用 `{name}_type` + `{name}_id` 两列关联，类型值默认为当前模型类名（可用 `morphMap()` 换成别名）。`typeField` / `idField` 默认由 `$name` 推导，`localKey` 默认为当前模型主键。

```php
class Post extends Model
{
    public function cover(): MorphOne
    {
        return $this->morphOne(Image::class, 'imageable');  // imageable_type + imageable_id
    }
}

$cover = Post::find(1)->cover;                    // ?Model
$cover = Post::find(1)->cover()->save(['url' => 'a.png']);
```

#### 多态一对多（morphMany）

```php
public function morphMany(
    string $modelClass,
    string $name,
    string $typeField = '',
    string $idField = '',
    string $localKey = ''
): MorphMany;
```

参数与 `morphOne()` 一致，读取结果为 `Model\Collection`。写入时会自动填充类型字段与外键。

```php
class Post extends Model
{
    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }
}

$comments = Post::find(1)->comments;                       // Model\Collection
Post::find(1)->comments()->save(['content' => 'hello']);
```

#### 多态反向（morphTo）

```php
public function morphTo(string $name = ''): MorphTo;
```

由当前模型的 `{name}_type` + `{name}_id` 解析出目标模型，`$name` 默认取关联方法名。

```php
class Comment extends Model
{
    public function commentable(): MorphTo
    {
        return $this->morphTo();   // 使用 commentable_id / commentable_type
    }
}

$comment = Comment::find(1);
$target = $comment->commentable;   // ?Model，可能为 Post / Video 等
Comment::with('commentable')->get(); // 按类型分组，每种类型一次查询
```

::: warning morphTo 的限制
`morphTo` 的类型要到运行期才知道，所以不支持 `has()/withCount()`，预载入也不接受闭包或嵌套参数（`with('commentable')` 可以直接用）。
:::

#### 多态多对多（morphToMany / morphedByMany）

```php
public function morphToMany(
    string $modelClass,
    string $name,
    string $middleClass,
    string $foreignPivotKey = '',   // 中间表指向父模型的外键，默认 {name}_id
    string $relatedPivotKey = ''    // 中间表指向关联模型的外键，默认 snake(关联模型类名)_id
): MorphToMany;

public function morphedByMany(
    string $modelClass,
    string $name,
    string $middleClass,
    string $foreignPivotKey = '',   // 中间表指向父模型的外键，默认 snake($this->name)_id
    string $relatedPivotKey = ''    // 中间表指向关联模型的外键，默认 {name}_id
): MorphToMany;                     // 反向：被哪些模型关联
```

中间表除两个外键外还需 `{name}_type` 列，查询与写入都会自动带上并过滤类型条件；`withPivot()` / `wherePivot()` / `attach()` / `detach()` / `sync()` 与普通多对多一致。

```php
class Post extends Model
{
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable', 'taggables');
    }
}

class Tag extends Model
{
    public function posts(): MorphToMany
    {
        return $this->morphedByMany(Post::class, 'taggable', 'taggables');
    }
}

$post = Post::find(1);
$post->tags;                              // Model\Collection
$post->tags()->attach(1);                 // 中间表自动写入 taggable_type
Post::with('tags')->get();
Post::has('tags')->get();                 // morphTo 除外，其余关联均支持
```

#### 多态类型映射（morphMap）

类型字段默认写完整类名；注册别名后写别名，便于重构类名：

```php
Model::morphMap([
    'post'  => Post::class,
    'video' => Video::class,
]);

Model::morphMap([], false);   // 重置映射（常用于测试之间隔离）
```

::: warning morphMap 是进程级的
映射表全局唯一，因为类型字段只是一串字符串，写入端和读取端必须用同一张表解析。

- 只在启动阶段注册（Swoole/Workerman 下运行期修改会影响所有请求）
- 未注册时类型字段写的是**完整类名**，改命名空间/类名会让历史行失效
- 生产环境建议注册白名单：未注册的别名会直接抛异常，避免从库里的值实例化任意类
:::

#### 预载入（with）

```php
User::with('userInfo')->get();
User::with('userInfo,messages')->get();

// 每个关联单独配置
User::with([
    'userInfo' => function ($query) {
        $query->field('id,user_id');
    },
])->get();

// 嵌套预载入
User::with('userInfo.user')->get();
```

::: warning 预载入字段必须包含关联键
关联预载入使用 `whereIn(外键, 主键集合)` 再回填。若用 `field()` 裁剪字段，必须包含 `localKey` / `foreignKey`，否则无法匹配：

```php
User::with(['userInfo' => fn ($q) => $q->field('id,user_id')])->get();
```
:::

::: tip 关联方法内的约束同样生效
预载入复用关联自身的查询，关联方法里写的默认过滤、排序会一并生效，不会出现"懒加载有过滤、预加载没过滤"：

```php
public function unread(): HasMany
{
    return $this->hasMany(Message::class, 'user_id', 'id')->where('is_read', 0);
}

User::with('unread')->get();   // where is_read = 0 生效
```

没有匹配记录的父模型会被置为 `null` / 空集合，之后访问不会再触发查询。
:::

::: tip 预载入会按批切分
父模型数量超过 `$eagerLoadChunkSize`（默认 500）时，预载入会分批执行，避免几千个 id 的 `whereIn` 压垮数据库。想调小/关闭可在模型里覆盖：

```php
protected int $eagerLoadChunkSize = 200;   // 0 或负数表示不分批
```
:::

#### 关联存在性查询

```php
User::has('messages')->get();                       // 有消息的用户
User::has('messages', '>=', 2)->get();              // 至少 2 条
User::doesntHave('messages')->get();                // 没有消息的用户
User::whereHas('messages', fn ($q) => $q->where('is_read', 0))->get();
User::whereDoesntHave('messages', fn ($q) => $q->where('is_read', 0))->get();

// OR 组合
User::where('status', 1)->orHas('messages')->get();

// 支持连点嵌套
User::has('userInfo.user')->get();
```

- 计数条件（`>= 2`）会改用 `(select count(*) ...)` 子查询比较，`>= 1` 走 `EXISTS`
- `whereHas` 的闭包作用在关联查询上，支持嵌套路径（闭包作用于最深一层）
- 操作符仅接受 `>= > = < <= <> !=`
- 相关子查询会自动跟随外层的 `alias()`；自关联（如用户关注用户）会自动给关联表生成唯一别名，`has('follows.follows')` 这类嵌套自关联也能正确关联

#### 统计关联数量

```php
$users = User::withCount('messages')->get();
$users[0]->messages_count;                              // int

User::withCount(['messages' => 'msg_total'])->get();    // 自定义别名
User::withCount('messages,roles')->get();               // 多条

// 嵌套：统计最深一层
User::withCount('posts.comments')->get();               // comments_count = 该用户所有文章下的评论总数
User::withCount('posts.comments.replies')->get();       // replies_count
```

`withCount` 用相关子查询生成字段，不会额外查库：

- 单层关联走 `(select count(*) ... where 关联列 = 外层键)`
- 嵌套关联会把上级关联串成 `EXISTS` 子查询，统计最内层；别名取路径最后一段（`posts.comments` → `comments_count`），可用 `['posts.comments' => 'comment_total']` 自定义
- 与 `has()` 一致，支持外层 `alias()` 和自关联自动别名

#### 后置预载入

```php
$user = User::find(1);
$user->load('userInfo', 'messages');       // 已有模型后置加载
$user->load(['userInfo' => fn ($q) => $q->field('id,user_id')]);
$user->loadMissing('roles');               // 已加载的跳过
$user->isRelationLoaded('roles');          // 是否已加载
$user->unsetRelation('roles');             // 丢弃已加载关联
```

### 查询作用域

局部作用域是 `scope{Name}` 方法，第一个参数为模型查询：

```php
class User extends Model
{
    public function scopeUsername(QueryInterface $query, string $value): void
    {
        $query->where('username', $value);
    }
}

User::scope('username', 'john')->get();
User::query()->username('john')->get();   // 动态调用 scopeUsername
```

::: warning 作用域名拼错会抛异常
`scope('noSuchScope')` 会抛 `InvalidArgumentException`，不会静默返回全表。
:::

作用域也可以通过实现 `ScopeInterface` 的类应用：

```php
use Larmias\Database\Model\Contracts\ScopeInterface;
use Larmias\Database\Model\Contracts\QueryInterface;

class ActiveScope implements ScopeInterface
{
    public function apply(QueryInterface $query, ...$args): void
    {
        $query->where('status', 1);
    }
}

User::scope(ActiveScope::class)->get();
```

全局作用域用 `$globalScope` 属性：

```php
class User extends Model
{
    protected array $globalScope = ['active'];
}

User::withoutGlobalScope('active')->get(); // 排除指定作用域
User::withoutGlobalScope()->get();         // 排除全部作用域
```

### 常用便捷方法

```php
// 查询或创建
$user = User::firstOrCreate(['email' => $email], ['name' => 'x']);
$user = User::firstOrNew(['email' => $email]);          // 只查不落库
$user = User::updateOrCreate(['email' => $email], ['name' => 'x']);

// 刷新
$user->refresh();          // 用数据库值覆盖当前实例（重置属性缓存与关联）
$fresh = $user->fresh();   // 返回新实例，不改动当前实例

// 变更追踪
$user->isDirty();                  // 有未保存改动
$user->isDirty(['name']);
$user->isClean();                  // 没有未保存改动
$user->getDirty();                 // ['name' => 'x']
$user->save();
$user->getChanges();               // 最近一次保存改动的字段
$user->wasChanged(['name']);

// 保存模型及其已加载的关联
$user->push();                     // 递归 save，全部成功返回 true

// 关联计数写入
$user->loadCount('messages');      // 写入 $user->messages_count
$user->loadCount(['messages' => 'msg_total']);

// 实例级自增自减（同时更新本地属性，可带额外字段）
$user->increment('integral', 5);
$user->decrement('integral', 3);
$user->increment('integral', 1, ['updated_by' => 1]);

// 输出裁剪
$user->only('id', 'name');
$user->except('password', 'remember_token');
$user->makeHidden('email')->toArray();
$user->makeVisible('email')->toArray();

// 静默保存（不触发模型事件）
$user->saveQuietly();
```

辅助方法：`wasRecentlyCreated()` 判断本次是否插入、`getKey()` / `getKeyName()` / `getQualifiedKeyName()` 取主键信息、`getTable()` 取表名。

::: tip firstOrCreate / updateOrCreate 的并发前提
两者都是“先查后写”，并发场景需要数据库唯一索引兜底，否则仍可能插入重复记录。
:::

::: warning guarded 在写库时生效
`fill()` 不拦截字段，`$guarded` 在 `save()` 写库时过滤；因此被 guard 的字段会留在模型数据里，但不会写进 SQL。
:::

### 模型事件

事件回调是**静态方法**，命名 `on{Studly(event)}`，接收当前模型实例；返回 `false` 会中断操作。

可用事件：

| 阶段 | 事件 |
| --- | --- |
| 取回 | `retrieved` |
| 保存 | `saving` / `saved` |
| 新增 | `creating` / `created` |
| 更新 | `updating` / `updated` |
| 删除 | `deleting` / `deleted` |
| 软删除恢复 | `restoring` / `restored` |

```php
class User extends Model
{
    public static function onCreating(self $user): void
    {
        $user->password = password_hash($user->password, PASSWORD_DEFAULT);
    }

    public static function onDeleting(self $user): bool
    {
        return $user->is_admin !== 1; // 返回 false 阻止删除
    }
}

$user->withEvent(false)->save(); // 临时关闭事件
$user->saveQuietly();           // 等价写法
$user->withoutEvents(fn () => $user->save());
```

#### 模型观察者

把副作用（审计、通知、清缓存）从模型里拆到独立类：

```php
class UserObserver
{
    public function __construct(private AuditLogger $logger) {}

    public function creating(User $user): void
    {
        $user->password = password_hash($user->password, PASSWORD_DEFAULT);
    }

    public function saved(User $user): void
    {
        $this->logger->log($user->getChanges());   // 能拿到本次改了什么
    }

    public function deleting(User $user): bool
    {
        return $user->is_admin !== 1;              // false 中断删除
    }
}

User::observe(UserObserver::class);                  // 类名：无参构造，按事件惰性实例化
User::observe(new UserObserver($logger));            // 实例
User::observe(fn () => new UserObserver($logger));   // 工厂：可注入依赖
// 工厂只在首次解析时调用，之后复用同一实例（注册/清理会重置缓存）
User::observe([FirstObserver::class, SecondObserver::class]);  // 多个
```

- 方法名就是事件名（`creating` / `saved` / `deleting` / `retrieved` …），参数是当前模型，返回 `false` 中断
- 触发顺序：**观察者（按注册顺序）→ 模型静态 `on{Event}`**；`saveQuietly()` / `withEvent(false)` 跳过全部
- 注册在父类上的观察者对子类同样生效
- 观察者是进程级静态注册，**只在启动阶段注册**（Swoole/Workerman 下不要在请求里注册）；测试可用 `User::clearObservers()` 或 `Model::flushObservers()` 清理

### 软删除

```php
use Larmias\Database\Model\Concerns\SoftDelete;

class User extends Model
{
    use SoftDelete;

    protected string $softDeleteField = 'deleted';          // 默认字段名
    protected string|int|null $softDeleteDefaultValue = 0;  // 未删除时的值
}
```

```php
$user->trashed();                 // 是否已被软删除
$user->delete();                  // 软删除（已软删除记录返回 false）
User::withTrashed()->get();       // 包含软删除
User::onlyTrashed()->get();       // 仅软删除
$user->queryWithTrashed()->get(); // 实例版本
$user->queryOnlyTrashed()->get();

$user->restore();                 // 恢复，派发 restoring/restored
$user->forceDelete(true)->delete(); // 先标记强制删除，再执行物理删除
```

软删除只写入软删除标记字段，不会清除模型的持久化状态：软删除后同一实例的 `isExists()` 仍为 `true`，因此可以直接调用 `restore()` 恢复或继续 `save()` 更新；只有物理删除（`forceDelete(true)->delete()`）才会将 `isExists()` 置为 `false`。

::: warning 软删除值类型由时间判定与 $cast 决定
`getSoftDeleteFieldType()` 先走时间字段判定（`$cast` / schema / 字段名通配），再回退到 `$cast`，最后默认 `integer`：

- `datetime` → `Y-m-d H:i:s.u`（带微秒；若列是 `DATETIME(0)` 会被截断）
- `timestamp` → 时间戳
- `int` / `integer` → `1`
- 其他类型（如显式声明的 `boolean` / `string`）会得到 `null`

默认的 `deleted`（`boolean` / `int`）写入 `1`；若软删除字段是 `DATETIME`，表结构可推导或列名形如 `deleted_at` 时会自动按时间写入，无需声明 `$cast`。
:::

::: tip $softDeleteDefaultValue 可以为 null
`withNoTrashed()` / `withInTrashed()` 在 `$softDeleteDefaultValue === null` 时分别生成 `IS NULL` / `IS NOT NULL`（当前实现已正确处理，不会绑定字符串 `'null'`）。查询条件使用表限定字段（支持 `{table}` 模板与别名），软删除写入的 `UPDATE ... SET` 只使用真实列名，不带表名或别名。
:::

`forceDelete()` 只是设置标记并返回模型，**必须再调用 `delete()`** 才会真正删除。

## 数据库事件与日志

连接层会在关键节点派发 PSR-14 事件：

| 事件 | 触发时机 | 公开属性 |
| --- | --- | --- |
| `Events\StatementPrepared` | PDO 预处理完成、执行前 | `connection`、`statement` |
| `Events\QueryExecuted` | SQL 执行完成 | `connection`、`sql`、`bindings`、`time` |
| `Events\TransactionBeginning` | 开启事务 | `connection` |
| `Events\TransactionCommitted` | 提交事务 | `connection` |
| `Events\TransactionRolledBack` | 回滚事务 | `connection` |

内置监听器 `Larmias\Database\Listener\DbQueryExecutedListener` 会把绑定参数内联后通过 `StdoutLoggerInterface::sql()` 输出。在 `config/listeners.php` 中注册即可：

```php
use Larmias\Database\Listener\DbQueryExecutedListener;

return [
    DbQueryExecutedListener::class,
];
```

也可以自行向监听提供者注册：

```php
use Larmias\Database\Events\QueryExecuted;
use Psr\EventDispatcher\ListenerProviderInterface;

/** @var ListenerProviderInterface $provider */
$provider = $container->get(ListenerProviderInterface::class);

$provider->on(QueryExecuted::class, function (QueryExecuted $event) {
    $sql = $event->connection->buildSql($event->sql, $event->bindings);
    // ...
});
```

## 异常

| 异常 | 说明 |
| --- | --- |
| `DBException` | 所有数据库异常基类，提供 `getSql()` / `getConfig()` |
| `PDOException` | 包装原生 `\PDOException`，额外提供 `getError()`（`errorInfo`） |
| `QueryException` | 查询构造/参数校验错误，如空 WHERE、非法操作符、非法标识符、方言限制（PostgreSQL 行锁与聚合/分组/UNION/DISTINCT 同用） |
| `StatementOutcomeUnknownException` | 语句已开始执行时连接断开，执行结果未知，不可盲目重试（继承自 `PDOException`） |
| `ResourceNotFoundException` | `firstOrFail()` / `findOrFail()` 未命中 |
| `TransactionException` | 事务状态异常 |
| `BindParamException` | 参数绑定失败，提供 `getBindings()` |

```php
use Larmias\Database\Exceptions\PDOException;

try {
    Db::table('users')->insert(['name' => 'John']);
} catch (PDOException $e) {
    $e->getSql();
    $e->getError(); // [SQLSTATE, driver code, message]
    $e->getConfig();
}
```

`PDOException` / `QueryException` 都继承自 `DBException`，所以统一捕获 `DBException` 即可拿到 `getSql()`。

连接断开时可重试：连接配置 `retry_times`（默认 `1`）控制断线/可重试错误的最大重试次数；事务中的语句不会重试。可重试错误指死锁类错误；锁等待超时（如 MySQL 的 `Lock wait timeout exceeded`）不会重试，因为失败的那一次已经等满了超时时间，立即重试只会再等同样长。若错误发生在语句开始执行之后，连接状态未知，会抛 `StatementOutcomeUnknownException` 而不是重试，避免重复写入。

连接池的通用参数与运行机制见 [连接池](/components/pool)。

## 表结构信息

```php
$connection = Db::connection();
$schema = $connection->getSchemaInfo('users');

// [
//     'fields' => ['id', 'name', ...],
//     'type' => ['id' => 'int', 'name' => 'string', ...],
//     'primaryKey' => ['id'],
//     'autoIncr' => ['id'],
//     'raw' => [...],
// ]
```

`getSchemaInfo(string $table, bool $force = false)` 会缓存列信息，`$force = true` 可强制刷新。MySQL 通过 `SHOW FULL COLUMNS`、SQLite 通过 `PRAGMA table_info`、PostgreSQL 通过 `information_schema.columns` 读取。模型 schema 自动注入依赖此方法。

SQLite 说明：

- 附加数据库使用限定名读取，如 `getSchemaInfo('aux.users')`；`main.users` 与 `aux.users` 的缓存互相独立。
- `autoIncr` 只对真正的单列 `INTEGER PRIMARY KEY` rowid 别名生效，`WITHOUT ROWID`、复合主键、`INTEGER PRIMARY KEY DESC` 不会报告为自增。
- 私有内存库（`:memory:`、`file::memory:`、`file::memory:?cache=private`、`file:name?mode=memory&cache=private`）的表结构缓存按连接实例隔离，关闭或重连时清理；`cache=shared` 共享库正常共享缓存。

PostgreSQL 的 `autoIncr` 通过 `is_identity` 或 `nextval(...)` 默认值判断，列类型映射如下（模型类型转换会使用）：

| PostgreSQL 列类型 | 映射 |
| --- | --- |
| `smallint` / `integer` / `bigint` / `serial` / `bigserial` / `bit` | `int` |
| `numeric` / `decimal` / `real` / `double precision` | `float` |
| `boolean` | `bool` |
| `timestamp ...` | `timestamp` |
| `date` | `date` |
| `character varying` / `text` / `jsonb` / `uuid` / `interval` / `time ...` | `string` |

列注释暂不读取，`raw` 里每列的 `comment` 固定为空字符串。类型识别现在按完整词匹配，`interval`、`point` 这类名字里含 `int` 的类型不会再被误判成 `int`。

## 与其它框架的差异与注意事项

- 选择字段用 `field()`，**没有** `select()`。
- 查询构造器的自增/自减用 `incr()` / `decr()`（链式后接 `update()`），**没有** `increment()` / `decrement()`；模型实例提供 `increment()` / `decrement()`，会同时更新本地属性。
- 分页定位用 `page(int $page, int $perPage = 25)`；返回分页器用 `paginate()`。
- `having()` 是「原生表达式 + 数组绑定」，不是 `where` 三元组。
- `update()` / `delete()` 必须带条件，否则抛 `QueryException`。
- 模型查询的软删除条件不会重复累积；`count()` / `value()` / `first()` 等不会改变原查询状态。
- `update()` 执行后会清空 `incr()` 指令与写入数据，同一查询二次调用会报错。
- `find()` 不改动原查询；`paginate()` 统计失败也不会破坏原查询的 `order / limit / offset / field / with`。
- 判空可以直接写 `where('field', null)` / `where('field', '=', null)`（生成 `IS NULL`），也可以继续使用 `whereNull()` / `whereNotNull()`。
- 软删除默认字段是 `deleted`、默认未删除值是 `0`，不是 `deleted_at` 时间戳；`DATETIME` 类型会自动识别，表结构无法推导时再声明 `$cast`。
- `forceDelete()` 只设置标记，必须链式调用 `delete()`。
- `Model::make()` 原样填充，`create()` / `save()` 才执行修改器和模型事件。
- 模型默认开启自动时间戳，表无 `create_time` / `update_time` 时需关闭。
- 连接池参数仅在协程环境生效；非协程环境固定单连接。
- PostgreSQL 下 `insertGetId()` 依赖 `primary_key`（默认 `id`），与真实自增主键不一致时需 `setPrimaryKey()`；显式写入主键会自动同步序列。
- PostgreSQL 的行锁不能与 `GROUP BY`、`HAVING`、`UNION`、`DISTINCT`、聚合/窗口函数同用，构造时会抛 `QueryException`。
- 只传 `offset()` 时三种方言都会生成合法 SQL（`LIMIT ALL` / `LIMIT -1` / 超大行数），无需手动补 `limit()`。
- 事务保存点默认开启，可用连接配置 `savepoints => false` 关闭；关闭后嵌套回滚会让最外层提交整体回滚并抛 `TransactionException`。
- `DbManager` 手动实例化后必须 `setEventDispatcher()`。
- 关联查询水合 `Pivot` 时会保留自定义子类以及表名、连接、管理器上下文；模型查询契约已声明 `setModel()`，自定义 `model_query_class` 实现需要提供该方法。
- 需要从非框架环境使用数据库组件时，不要依赖 `DatabaseServiceProvider` 的自动注册，直接实例化 `DbManager` 即可。
