# 数据库

Larmias 提供了强大的数据库操作功能，支持多种数据库驱动，包括 MySQL 和 SQLite，提供了查询构造器和 ORM 模型。

## 基本使用

### 数据库连接

```php
use Larmias\Database\DbManager;
use Larmias\Database\Db;

// 创建数据库管理器
$dbManager = new DbManager($container, $config);

// 获取默认连接
$connection = $dbManager->connection();

// 获取指定连接
$connection = $dbManager->connection('mysql');

// 使用门面
$connection = Db::connection();
```

### 配置数据库连接

```php
// config/database.php

return [
    'default' => 'mysql',
    
    'connections' => [
        'mysql' => [
            'type' => 'mysql',
            'host' => 'localhost',
            'port' => 3306,
            'database' => 'test',
            'username' => 'root',
            'password' => 'password',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'options' => [
                PDO::ATTR_STRINGIFY_FETCHES => false,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        ],
        
        'sqlite' => [
            'type' => 'sqlite',
            'database' => '/path/to/database.sqlite',
        ],
    ],
];
```

## 查询构造器

### 基本查询

```php
use Larmias\Database\Db;

// 查询所有记录
$users = Db::table('users')->get();

// 查询第一条记录
$user = Db::table('users')->first();

// 根据 ID 查询
$user = Db::table('users')->find(1);

// 根据条件查询
$users = Db::table('users')->where('status', 1)->get();

// 查询指定字段
$users = Db::table('users')->select('id', 'name', 'email')->get();

// 查询并分页
$users = Db::table('users')->paginate(15);
```

### 条件查询

```php
// 基本条件
$users = Db::table('users')->where('status', 1)->get();

// 多条件 AND
$users = Db::table('users')
    ->where('status', 1)
    ->where('age', '>', 18)
    ->get();

// 多条件 OR
$users = Db::table('users')
    ->where('status', 1)
    ->orWhere('vip', 1)
    ->get();

// 数组条件
$users = Db::table('users')->where([
    'status' => 1,
    'age' => ['>', 18]
])->get();

// 嵌套条件
$users = Db::table('users')
    ->where(function ($query) {
        $query->where('status', 1)
              ->orWhere('vip', 1);
    })
    ->get();

// IN 条件
$users = Db::table('users')->whereIn('id', [1, 2, 3])->get();

// NOT IN 条件
$users = Db::table('users')->whereNotIn('id', [1, 2, 3])->get();

// NULL 条件
$users = Db::table('users')->whereNull('deleted_at')->get();

// NOT NULL 条件
$users = Db::table('users')->whereNotNull('deleted_at')->get();

// BETWEEN 条件
$users = Db::table('users')->whereBetween('age', [18, 30])->get();

// LIKE 条件
$users = Db::table('users')->where('name', 'like', '%john%')->get();
```

### 排序、分组和限制

```php
// 排序
$users = Db::table('users')->orderBy('created_at', 'desc')->get();
$users = Db::table('users')->orderBy('name', 'asc')->orderBy('age', 'desc')->get();

// 随机排序
$users = Db::table('users')->inRandomOrder()->get();

// 分组
$users = Db::table('users')
    ->select('status', Db::raw('COUNT(*) as count'))
    ->groupBy('status')
    ->get();

// 限制数量
$users = Db::table('users')->limit(10)->get();

// 偏移和限制
$users = Db::table('users')->offset(10)->limit(5)->get();

// 简化分页
$users = Db::table('users')->forPage(2, 15)->get(); // 第2页，每页15条
```

### 聚合查询

```php
// 计数
$count = Db::table('users')->count();
$count = Db::table('users')->where('status', 1)->count();

// 最大值
$max = Db::table('users')->max('age');

// 最小值
$min = Db::table('users')->min('age');

// 平均值
$avg = Db::table('users')->avg('age');

// 求和
$sum = Db::table('orders')->sum('amount');

// 存在性检查
$exists = Db::table('users')->where('email', 'john@example.com')->exists();
```

### 连接查询

```php
// 内连接
$users = Db::table('users')
    ->join('profiles', 'users.id', '=', 'profiles.user_id')
    ->select('users.*', 'profiles.avatar')
    ->get();

// 左连接
$users = Db::table('users')
    ->leftJoin('posts', 'users.id', '=', 'posts.user_id')
    ->get();

// 多连接
$users = Db::table('users')
    ->join('profiles', 'users.id', '=', 'profiles.user_id')
    ->leftJoin('posts', 'users.id', '=', 'posts.user_id')
    ->get();
```

### 插入数据

```php
// 插入单条记录
$id = Db::table('users')->insertGetId([
    'name' => 'John Doe',
    'email' => 'john@example.com',
    'created_at' => date('Y-m-d H:i:s')
]);

// 插入多条记录
Db::table('users')->insert([
    ['name' => 'John Doe', 'email' => 'john@example.com'],
    ['name' => 'Jane Smith', 'email' => 'jane@example.com']
]);

// 忽略重复插入
Db::table('users')->insertOrIgnore([
    ['name' => 'John Doe', 'email' => 'john@example.com'],
    ['name' => 'Jane Smith', 'email' => 'jane@example.com']
]);
```

### 更新数据

```php
// 更新记录
$affected = Db::table('users')
    ->where('id', 1)
    ->update([
        'name' => 'John Smith',
        'updated_at' => date('Y-m-d H:i:s')
    ]);

// 增加字段值
Db::table('users')->where('id', 1)->increment('login_count');

// 减少字段值
Db::table('users')->where('id', 1)->decrement('login_count');

// 增加指定值
Db::table('users')->where('id', 1)->increment('login_count', 5);
```

### 删除数据

```php
// 删除记录
$affected = Db::table('users')->where('id', 1)->delete();

// 批量删除
$affected = Db::table('users')->whereIn('id', [1, 2, 3])->delete();

// 清空表
Db::table('users')->truncate();
```

### 事务处理

```php
// 开启事务
Db::beginTransaction();

try {
    // 执行一系列操作
    Db::table('users')->insert(['name' => 'John']);
    Db::table('profiles')->insert(['user_id' => 1, 'avatar' => 'avatar.jpg']);
    
    // 提交事务
    Db::commit();
} catch (\Exception $e) {
    // 回滚事务
    Db::rollBack();
    throw $e;
}

// 使用闭包处理事务
Db::transaction(function () {
    Db::table('users')->insert(['name' => 'John']);
    Db::table('profiles')->insert(['user_id' => 1, 'avatar' => 'avatar.jpg']);
});
```

## 模型

### 定义模型

```php
use Larmias\Database\Model;

class User extends Model
{
    // 指定表名
    protected ?string $table = 'users';
    
    // 指定主键
    protected string $primaryKey = 'id';
    
    // 主键是否自增
    protected bool $incrementing = true;
    
    // 指定连接
    protected ?string $connection = 'mysql';
    
    // 可批量赋值的字段
    protected array $fillable = ['name', 'email', 'password'];
    
    // 不可批量赋值的字段
    protected array $guarded = ['id', 'created_at', 'updated_at'];
    
    // 隐藏字段
    protected array $hidden = ['password', 'remember_token'];
    
    // 显示字段
    protected array $visible = ['id', 'name', 'email'];
    
    // 字段类型转换
    protected array $casts = [
        'is_active' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
```

### 基本操作

```php
// 创建记录
$user = User::create([
    'name' => 'John Doe',
    'email' => 'john@example.com',
    'password' => bcrypt('password')
]);

// 查询所有记录
$users = User::all();

// 根据 ID 查询
$user = User::find(1);

// 根据条件查询
$users = User::where('status', 1)->get();

// 查询第一条记录
$user = User::where('email', 'john@example.com')->first();

// 查询或创建
$user = User::firstOrCreate(['email' => 'john@example.com'], [
    'name' => 'John Doe'
]);

// 更新记录
$user = User::find(1);
$user->name = 'John Smith';
$user->save();

// 批量更新
User::where('status', 0)->update(['status' => 1]);

// 删除记录
$user = User::find(1);
$user->delete();

// 批量删除
User::whereIn('id', [1, 2, 3])->delete();
```

### 模型关联

```php
// 一对一关联
class User extends Model
{
    public function profile()
    {
        return $this->hasOne(Profile::class, 'user_id', 'id');
    }
}

class Profile extends Model
{
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}

// 一对多关联
class User extends Model
{
    public function posts()
    {
        return $this->hasMany(Post::class, 'user_id', 'id');
    }
}

class Post extends Model
{
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}

// 多对多关联
class User extends Model
{
    public function roles()
    {
        return $this->belongsToMany(Role::class, 'user_roles', 'user_id', 'role_id');
    }
}

class Role extends Model
{
    public function users()
    {
        return $this->belongsToMany(User::class, 'user_roles', 'role_id', 'user_id');
    }
}
```

### 使用关联

```php
// 获取关联数据
$user = User::find(1);
$profile = $user->profile; // 一对一
$posts = $user->posts; // 一对多
$roles = $user->roles; // 多对多

// 预加载关联
$users = User::with('profile', 'posts')->get();

// 嵌套预加载
$users = User::with('posts.comments')->get();

// 延迟预加载
$users = User::all();
$users->load('profile');

// 关联查询
$users = User::whereHas('posts', function ($query) {
    $query->where('status', 1);
})->get();
```

### 模型事件

```php
class User extends Model
{
    // 模型创建前
    protected static function creating($user)
    {
        $user->password = bcrypt($user->password);
    }
    
    // 模型创建后
    protected static function created($user)
    {
        Log::info('用户创建', ['user_id' => $user->id]);
    }
    
    // 模型更新前
    protected static function updating($user)
    {
        // 更新前逻辑
    }
    
    // 模型更新后
    protected static function updated($user)
    {
        // 更新后逻辑
    }
    
    // 模型删除前
    protected static function deleting($user)
    {
        // 删除前逻辑
    }
    
    // 模型删除后
    protected static function deleted($user)
    {
        // 删除后逻辑
    }
}
```

### 模型作用域

```php
class User extends Model
{
    // 局部作用域
    public function scopeActive($query)
    {
        return $query->where('status', 1);
    }
    
    public function scopeOfAge($query, $age)
    {
        return $query->where('age', '>', $age);
    }
    
    // 使用局部作用域
    $activeUsers = User::active()->get();
    $adultUsers = User::ofAge(18)->get();
    
    // 全局作用域
    protected static function boot()
    {
        static::addGlobalScope('active', function ($query) {
            $query->where('status', 1);
        });
    }
    
    // 移除全局作用域
    $users = User::withoutGlobalScope('active')->get();
}
```

### 软删除

```php
use Larmias\Database\Model\Concerns\SoftDelete;

class User extends Model
{
    use SoftDelete;
    
    // 软删除字段
    protected string $deletedAt = 'deleted_at';
    
    // 软删除
    $user = User::find(1);
    $user->delete(); // 软删除
    
    // 查询包含软删除的记录
    $users = User::withTrashed()->get();
    
    // 只查询软删除的记录
    $users = User::onlyTrashed()->get();
    
    // 恢复软删除的记录
    $user = User::withTrashed()->find(1);
    $user->restore();
    
    // 永久删除
    $user = User::withTrashed()->find(1);
    $user->forceDelete();
}
```

## 数据库事件

```php
// 查询执行事件
Db::listen(function ($query, $bindings, $time) {
    Log::info('数据库查询', [
        'sql' => $query,
        'bindings' => $bindings,
        'time' => $time
    ]);
});

// 事务事件
Db::transaction(function () {
    // 事务开始
}, function () {
    // 事务提交
}, function () {
    // 事务回滚
});
```