# 数据库

`larmias/database` 提供 PDO 连接管理、链式查询构造器与轻量 ORM 模型，内置 MySQL / SQLite 驱动和连接池。查询构造器与模型共享同一套 Builder，支持字段过滤、类型转换、关联、软删除、模型事件与查询作用域。

整体调用链：

```text
Db 门面 ──▶ DbManager ──▶ DbProxy（按连接名缓存）──▶ DbPool ──▶ MysqlConnection / SqliteConnection
                                   │
                                   └── newQuery() ──▶ Query ──▶ MysqlBuilder / SqliteBuilder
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
            // 连接类型：mysql / sqlite，或完整的连接类名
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
            'database' => env('DB2_DATABASE', ':memory:'),
            'prefix' => env('DB_PREFIX', ''),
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
    ],
];
```

`DbManager` 读取 `database.*` 配置，`default` 决定默认连接名。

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

::: tip PDO options 只能补充、不能覆盖默认值
`PDOConnection::getOptions()` 的合并顺序是「内置默认选项 + 配置 options」，同名键以默认值为准。因此 `options` 只能追加新选项，无法覆盖内置的 `ERRMODE`、`EMULATE_PREPARES` 等；确有需要时请自定义连接类。
:::

## 获取连接与查询入口

`Db` 门面（`Larmias\Database\Db`）的访问器是 `DbManagerInterface`。所有静态调用经 `DbManager::__call()` 转发到 `newQuery($this->connection())`，因此 `Db::table()` 等等价于在默认连接上新建一个查询：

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
`DbManager` 的构造签名为 `__construct(ContainerInterface $container, array $config = [])`。如果绕过容器手动创建，必须再调用 `setEventDispatcher()`，否则 `connection()` 内部 `getEventDispatcher()` 会因非空类型属性未初始化而报错：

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
Larmias 使用 `field()` 选择字段，**没有** `select()`。`field()` 内部用 `array_unique` 去重，多次调用会累加字段。
:::

字段转义由 Builder 负责：MySQL 下标识符必须是 `[A-Za-z_][A-Za-z0-9_]*`，非法标识符抛 `QueryException`。`field()` 收到含 `(`、引号或 `<` 的字符串时，会自动转成 `fieldRaw()` 原生表达式。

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

// EXISTS 建议直接用 whereRaw，避免字段前缀问题
Db::table('users')->whereRaw('EXISTS (SELECT 1 FROM orders WHERE orders.user_id = users.id)');
Db::table('users')->whereRaw('NOT EXISTS (SELECT 1 FROM orders WHERE orders.user_id = users.id)');

// 嵌套条件（自动加括号）
Db::table('users')->whereClosure(function ($q) {
    $q->where('a', 1)->orWhere('b', 2);
});

// 条件成立时才追加
Db::table('users')->when($onlyVip, fn ($q) => $q->where('vip', 1));
Db::table('users')->when($onlyVip, fn ($q) => $q->where('vip', 1), fn ($q) => $q->where('vip', 0));
```

::: warning whereExists() 当前会拼出字段前缀
`whereExists(string $field, mixed $value)` 会把 `$field` 原样放在 `EXISTS` 前面，生成 `` `field` EXISTS ( ... ) ``，不符合 SQL 语法。需要 EXISTS 条件时请使用 `whereRaw('EXISTS (...)')`，不要用 `whereExists()` / `whereNotExists()`。
:::

`whereNull()`、`whereNotNull()`、`whereIn()`、`whereNotIn()`、`whereBetween()`、`whereLike()` 等系列方法末尾都带 `$logic` 参数（`whereNull` 为第二个参数）；`whereColumn()` 的 `$logic` 是第四个参数。

::: warning 判空不要传 null 作为第二个参数
`where('field', null)` 会被当成**字符串原生条件**，而 `where('field', '=', null)` 会把 `null` 与操作符互换，生成错误条件。判空请使用 `whereNull()` / `whereNotNull()`，或 `where('field', 'NULL')`。
:::

操作符白名单：`=`、`!=`、`<>`、`<`、`>`、`<=`、`>=`、`<=>`、`LIKE`、`NOT LIKE`、`IN`、`NOT IN`、`BETWEEN`、`NOT BETWEEN`、`NULL`、`IS NULL`、`NOT NULL`、`IS NOT NULL`、`EXISTS`、`NOT EXISTS`、`COLUMN`，非法操作符抛 `QueryException`。

### 排序、分组与 HAVING

```php
Db::table('users')->orderBy('created_at', 'desc');
Db::table('users')->orderBy(['created_at', 'id'], 'desc'); // 多字段同一方向
Db::table('users')->orderBy('id');                          // 不带方向
Db::table('users')->orderByRaw('FIELD(id, 1, 2, 3)');

Db::table('users')->groupBy('status');
Db::table('users')->groupBy(['status', 'type']);
Db::table('users')->groupByRaw('DATE(created_at)');

// HAVING 是「原生表达式 + 绑定参数」，不是 where 式三元组
Db::table('users')->groupBy('status')->having('COUNT(*) > ?', [1]);
Db::table('users')->groupBy('status')->orHaving('SUM(amount) > ?', [100]);
```

::: warning having() 签名与 where() 不同
`having(string $expression, array $bindings = [])`。不要写成 `having('count >', 1)`——第二个参数必须是数组。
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

`offset()` / `limit()` 负数会抛 `QueryException`；`page()` 要求页码与每页数量均大于 0。

`paginate()` 签名：

```php
paginate(int $perPage = 25, string $pageName = 'page', ?int $page = null, array $config = [])
```

`$config` 支持 `query`（URL 额外参数）、`fragment`（URL 锚点）、`page_name`、`page`、`per_page`、`total`、`simple`。未显式传入 `page` 时从当前请求的 `$pageName` 查询参数读取。`simple=true` 时跳过 `count()` 总数统计。

分页器的渲染与更多配置见 [分页](/components/pagination)。

`chunk()` 签名 `chunk(int $count, callable $callback, string $column = 'id', string $order = 'asc')`，通过 `$column` 游标翻页，适合大表遍历；`$column` 建议用唯一且有序的列。

### 聚合

```php
Db::table('users')->count();
Db::table('users')->count('id');
Db::table('users')->sum('amount');
Db::table('users')->min('age');
Db::table('users')->max('age');
Db::table('users')->avg('age');
```

`count()` 返回 `int`，其余返回 `float`。带 `groupBy()` 的 `count()` 会自动包一层子查询统计分组数量。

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
Db::table('a')->unionAll('SELECT * FROM b');

Db::table('users')->where('id', 1)->lockForUpdate(); // MySQL: FOR UPDATE
Db::table('users')->where('id', 1)->sharedLock();    // MySQL: LOCK IN SHARE MODE

Db::table('users')->forceIndex('idx_name');          // MySQL: FORCE INDEX
Db::table('users')->comment('user list');            // 输出 /* user list */
```

`forceIndex()` 与 `sharedLock()` 是 MySQL 语义；`SqliteBuilder` 会忽略锁，`FORCE INDEX` 在 SQLite 下不可用。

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
Builder 检测到 WHERE 为空会抛 `QueryException('Update condition cannot be empty')` 或 `Delete condition cannot be empty`，避免误伤全表。
:::

`insertAll()` 以第一行的键作为列集合，后续行必须是相同的列顺序；`incr()` / `decr()` 的步长支持浮点数。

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
```

`buildSql(int $buildType = QueryInterface::BUILD_SQL_SELECT, bool $sub = false)` 支持 `BUILD_SQL_INSERT`、`BUILD_SQL_BATCH_INSERT`、`BUILD_SQL_DELETE`、`BUILD_SQL_UPDATE`。注意这里只是拼接 SQL（绑定值已内联），不会执行。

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

同一个 `DbProxy` 在协程上下文中通过 Context 复用连接，事务期间查询会落在同一物理连接上。嵌套事务通过事务计数器实现（并非数据库 SAVEPOINT）：

```php
Db::beginTransaction();
Db::beginTransaction(); // 计数 +1，不再真正 BEGIN
Db::commit();           // 计数 -1，仍不提交
Db::commit();           // 计数归零，真正提交
```

`commit()` / `rollback()` 在计数为 0 或连接已不在事务中时会抛 `TransactionException`。如果没有开启事务就调用，`DbProxy` 从 Context 取不到事务对象，会触发 PHP 运行时错误，请确保成对调用。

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

实例状态相关方法：

```php
$user->isExists();          // 当前模型是否对应一条已存在记录
$user->exists(false);       // 手动修改存在标记
$user->getData();           // 当前数据
$user->getOrigin();         // 原始数据（用于计算变更）
$user->getPrimaryValue();
$user->refreshOrigin();
```

内部通过受保护的 `getChangedData()` 比较 `data` 与 `origin`，计算需要更新的字段。

`save()` 更新时只写入与 `origin` 不同的字段；没有变化时直接返回 `true`。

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

模型上的未知方法会经 `__call` / `__callStatic` 转发到模型查询，所以 `User::where(...)`、`User::orderBy(...)`、`$user->incr(...)` 都可用。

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

- 非数据表字段会被静默过滤，不会写入；
- 整数/浮点/布尔/时间列即使不写 `$cast` 也会按 schema 自动转换；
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
| `date` / `date:Y-m-d` | `Date` 对象格式化 | 格式化 |
| `datetime` / `datetime:Y-m-d` | `DateTime` 对象格式化 | 格式化 |
| `timestamp` | 时间戳整数 | 时间戳整数 |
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

::: warning 转换参数不要再包含冒号
类型参数通过 `:` 分隔、`,` 分隔多个参数（`explode(':', $type)`）。因此 `datetime:Y-m-d H:i:s` 只会取到 `Y-m-d H`。需要完整时间格式时，建议在模型里用访问器/修改器处理，或使用 `datetime` 默认格式。
:::

`schema` 提供兜底类型（`int/float/bool/string/timestamp/datetime/date`），`$cast` 优先。JSON 列在 schema 中被识别为 `string`，需要显式声明 `json`。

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
通过 `$user->userInfo` 懒加载的关联只写入属性缓存，不会进入 `$data`。如需序列化输出关联，请使用 `with()` 预载入，或把关联名加入 `$append`。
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

关联方法定义在 `Model\Concerns\RelationShip`：

```php
public function hasOne(string $modelClass, string $foreignKey = '', string $localKey = ''): HasOne;
public function belongsTo(string $modelClass, string $foreignKey = '', string $localKey = ''): BelongsTo;
public function hasMany(string $modelClass, string $foreignKey = '', string $localKey = ''): HasMany;
public function belongsToMany(string $modelClass, string $middleClass, string $foreignKey = '', string $localKey = ''): BelongsToMany;
```

默认键规则：

| 关联 | 默认 foreignKey | 默认 localKey |
| --- | --- | --- |
| `hasOne` / `hasMany` | `snake($this->name)_id` | 当前模型主键 |
| `belongsTo` | `snake(关联模型类名)_id` | 关联模型主键 |
| `belongsToMany` | `snake(关联模型类名)_id` | `snake($this->name)_id` |

建议显式传键，避免 `$name` 与类名推导不符合预期。

```php
class User extends Model
{
    public function userInfo(): HasOne
    {
        return $this->hasOne(UserInfo::class, 'user_id', 'id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'user_id', 'id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_role', 'role_id', 'user_id');
    }
}

class UserInfo extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}
```

#### 读取关联

```php
$user = User::find(1);

$user->userInfo;             // HasOne 结果，?Model
$user->messages;             // HasMany 结果，Model\Collection
$user->roles;                // BelongsToMany 结果，Model\Collection

// 关联本身也是查询构造器，可继续链式
$user->messages()->where('is_read', 0)->orderBy('id', 'desc')->get();
$user->userInfo()->field('id,user_id,address')->first();
```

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

#### 保存关联

```php
// 一对一 / 一对多：自动写入外键
$user->userInfo()->save(['age' => 18, 'address' => '...']);
$user->messages()->save(['content' => 'hello']);

// 多对多：save 等价 attach
$user->roles()->save([1, 2, 3]);                 // 返回 Pivot[]
$user->roles()->attach(1, ['created_at' => ...]); // 返回单个 Pivot
$user->roles()->attached(1);                      // ?Pivot
$user->roles()->detach([1, 2]);                   // 只删中间表
$user->roles()->detach([1, 2], true);             // 同时删除关联模型（destroy）
$user->roles()->detach();                         // 清空当前模型全部关联

// 同步（差异增删，返回 attached/detached/updated）
$changes = $user->roles()->sync([1, 3, 5]);
```

多对多查询会额外读取中间表字段并以 `pivot` 关联挂到模型上：`$role->pivot->user_id`。

`$middleClass` 可以是中间表名，也可以是继承 `Pivot` 的模型类；未找到类时按表名创建 `Pivot`。`Pivot` 默认关闭自动时间戳。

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

### 模型事件

事件回调是**静态方法**，命名 `on{Studly(event)}`，接收当前模型实例；返回 `false` 会中断操作。

可用事件：

| 阶段 | 事件 |
| --- | --- |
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
```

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

::: warning 软删除值类型由 $cast 决定
`getSoftDeleteValue()` 只看 `$softDeleteField` 在 `$cast` 中的类型：

- `datetime` → `Y-m-d H:i:s.u`（带微秒；若列是 `DATETIME(0)` 会被截断）
- `timestamp` / `int` / `integer` → 时间戳或 `1`
- 未声明时默认按 `integer` 写入 `1`
- 其他类型（如 `boolean` / `string`）会得到 `null`

若软删除字段是 `deleted_at` 时间类型，必须声明 `$cast = ['deleted_at' => 'datetime']`，否则会往时间列写 `1`。
:::

::: warning 不建议把 $softDeleteDefaultValue 设为 null
`withNoTrashed()` / `withInTrashed()` 在 `$softDeleteDefaultValue === null` 时传入的是小写的 `'null'` / `'not null'`，会被 `where()` 当成普通值绑定，生成 `= 'null'` 而不是 `IS NULL`。请使用默认的 `0` / `1` 等非 NULL 标记值。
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
| `QueryException` | 查询构造/参数校验错误，如空 WHERE、非法操作符、非法标识符 |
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

`getSchemaInfo(string $table, bool $force = false)` 会对列信息做进程内静态缓存（`Connections\Schema::$cache`，键为 `host:port@database.table`）。MySQL 通过 `SHOW FULL COLUMNS`，SQLite 通过 `PRAGMA table_info` 获取。模型 schema 自动注入即依赖此方法。

## 与其它框架的差异与注意事项

- 选择字段用 `field()`，**没有** `select()`。
- 自增/自减用 `incr()` / `decr()`，**没有** `increment()` / `decrement()`。
- 分页定位用 `page(int $page, int $perPage = 25)`；返回分页器用 `paginate()`。
- `having()` 是「原生表达式 + 数组绑定」，不是 `where` 三元组。
- `update()` / `delete()` 必须带条件，否则抛 `QueryException`。
- 判空用 `whereNull()` / `whereNotNull()`，不要把 `null` 作为 `where` 第二参。
- 软删除默认字段是 `deleted`、默认未删除值是 `0`，不是 `deleted_at` 时间戳；时间类型需自行声明 `$cast`。
- `forceDelete()` 只设置标记，必须链式调用 `delete()`。
- `Model::make()` 原样填充，`create()` / `save()` 才执行修改器和模型事件。
- 模型默认开启自动时间戳，表无 `create_time` / `update_time` 时需关闭。
- 连接池参数仅在协程环境生效；非协程环境固定单连接。
- `DbManager` 手动实例化后必须 `setEventDispatcher()`。
