# 数据库迁移

`larmias/database-migration` 提供数据库结构迁移与数据填充能力，基于 `cakephp/phinx` `0.16.12` 适配 larmias，命名空间为 `Larmias\Database\Migration`。

- 连接配置复用 `config/database.php`，不单独维护连接信息。
- 默认版本表为 `migrations`（带表前缀时自动加上前缀）。
- 支持 `mysql`、`pgsql`、`sqlite` 三种数据库。
- 命令统一为 `migrate:*` 与 `seed:*`，直接使用 larmias 命令行体系。

## 安装与配置

组件已内置在框架仓库中，无需额外 `composer require`。发布迁移配置 `config/migration.php`：

```bash
php bin/larmias vendor:publish -p "Larmias\Database\Migration\Providers\MigrationServiceProvider"
```

配置文件模板（`src/database-migration/publish/migration.php`）：

```php
use function Larmias\Support\env;

return [
    // 使用的数据库连接名，留空时取 database.default
    'connection' => env('MIGRATION_CONNECTION', null),
    // 版本记录表名，默认 migrations
    'version_table' => 'migrations',
    // 迁移目录，相对应用根目录；也可用 ['命名空间' => '路径'] 指定每个目录的命名空间
    'migration_paths' => ['database/migrations'],
    // 种子目录
    'seed_paths' => ['database/seeds'],
    // 默认迁移命名空间
    'namespace' => 'Database\\Migrations',
    // 默认迁移模板风格：up_down 或 change
    'template' => 'up_down',
    // 迁移执行顺序：creation（按文件名版本号）或 execution（按执行时间）
    'version_order' => 'creation',
    // 表前缀覆盖：null 时跟随 database 连接配置的 prefix，显式空字符串表示关闭前缀
    'table_prefix' => null,
];
```

配置桥接行为：

| 迁移配置 | 来源与说明 |
| --- | --- |
| 连接环境 | `database.connections` 中每个连接生成一个环境，环境名即连接名 |
| 默认连接 | `migration.connection` → `database.default` → 第一个连接 |
| 表前缀 | `migration.table_prefix`（非 null 时优先）→ 连接的 `prefix` |
| 版本表 | `version_table` 加上表前缀后写入环境的 `migration_table` |
| DSN | 由 `database` 对应连接类的 `parseDsn()` 生成，显式 `dsn` 优先 |
| 类型归一化 | `postgres` / `postgresql` 自动归一化为 `pgsql`（大小写不敏感） |
| 不支持的数据库类型 | 抛出 `InvalidArgumentException`，提示仅支持 `mysql`、`pgsql`、`sqlite` |

`migration_paths` / `seed_paths` 支持字符串、索引数组与 `命名空间 => 相对路径` 关联数组；相对路径以应用根目录 `rootPath` 解析。多个目录可分别指定命名空间：

```php
'migration_paths' => [
    'Database\Migrations' => 'database/migrations',
    'Modules\Billing\Migrations' => 'modules/billing/database/migrations',
],
```

说明：

- `MIGRATION_ENVIRONMENT` 环境变量可覆盖默认连接（兼容旧 `PHINX_ENVIRONMENT`）。
- `table_prefix` 为 `null` 时跟随数据库连接的 `prefix`，显式设为 `''` 可关闭前缀；启用前缀后版本表与业务表都会带前缀（如 `pre_migrations`、`pre_users`）。
- SQLite 的 `database` 支持 `:memory:` 或文件路径；相对路径以应用 `rootPath` 解析，文件路径按配置原样使用（不会自动追加 `.sqlite3` 后缀）。

## 命令

| 命令 | 说明 |
| --- | --- |
| `migrate:init` | 创建迁移与种子目录；可传 `[path]` 只初始化指定目录 |
| `migrate:create` | 生成迁移文件，必填 CamelCase 类名 |
| `migrate:run` | 执行迁移 |
| `migrate:rollback` | 回滚最后一批或回滚到指定版本 |
| `migrate:status` | 查看迁移状态，支持 `text` / `json` 输出 |
| `migrate:breakpoint` | 设置、取消或清除迁移断点 |
| `migrate:test` | 校验配置与数据库连通性，成功输出 `success!` |
| `seed:create` | 生成种子文件 |
| `seed:run` | 执行种子 |

除 `migrate:init` 外，迁移与种子命令均支持 `-c, --connection` 指定数据库连接名，默认为配置的默认连接。

### 创建与执行

```bash
# 初始化目录
php bin/larmias migrate:init

# 创建迁移：生成 database/migrations/20261220120500_create_users.php
php bin/larmias migrate:create CreateUsers

# 使用 change 风格模板
php bin/larmias migrate:create AddAgeToUsers --style=change

# 执行迁移，可指定连接、目标版本、日期、数量与试运行
php bin/larmias migrate:run
php bin/larmias migrate:run -c pgsql
php bin/larmias migrate:run -t 20261220120500
php bin/larmias migrate:run -k 3
php bin/larmias migrate:run --dry-run

# 仅标记为已执行而不真正运行
php bin/larmias migrate:run --fake
```

### 状态、回滚与断点

```bash
# 查看状态（json 格式便于脚本处理）
php bin/larmias migrate:status
php bin/larmias migrate:status -f json

# 回滚最后一批迁移；指定目标版本或日期
php bin/larmias migrate:rollback
php bin/larmias migrate:rollback -t 20261220120500
php bin/larmias migrate:rollback -d 20261220
php bin/larmias migrate:rollback --force
php bin/larmias migrate:rollback --dry-run

# 断点：阻止回滚超过指定版本
php bin/larmias migrate:breakpoint -s -t 20261220120500
php bin/larmias migrate:breakpoint -u -t 20261220120500
php bin/larmias migrate:breakpoint -r
```

- `migrate:run -k N` 的 `N` 必须是正整数；当 `N` 超过待执行迁移数量时自动执行到最后一个可用迁移。
- `migrate:status` 的退出码：全部已执行或为空时为 `0`，存在未执行的迁移为 `2`，存在已回滚（down）的迁移为 `3`。
- `migrate:status -f json` 的标准输出为纯 JSON，连接、格式等提示信息写入 stderr，可直接通过管道交给 `jq` 或其他脚本解析。
- `migrate:breakpoint` 的 `-s`、`-u`、`-r` 互斥。

`migrate:test` 会校验迁移目录、默认连接是否存在，并实际执行一次 `SELECT 1`。

### 种子

```bash
# 生成 database/seeds/UserSeeder.php
php bin/larmias seed:create UserSeeder

# 执行全部种子，或指定多个种子类名（支持短类名或完整类名）
php bin/larmias seed:run
php bin/larmias seed:run -s UserSeeder
php bin/larmias seed:run -s UserSeeder -s PostSeeder
php bin/larmias seed:run -s "Database\Migrations\UserSeeder"
```

## 编写迁移

默认使用 `up_down` 模板：

```php
<?php

declare(strict_types=1);

namespace Database\Migrations;

use Larmias\Database\Migration\Migration\AbstractMigration;

final class CreateUsers extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('users', ['id' => 'id']);
        $table->addColumn('name', 'string', ['limit' => 64])
            ->addColumn('email', 'string', ['limit' => 128])
            ->addColumn('created_at', 'datetime', ['null' => true])
            ->addIndex(['email'], ['unique' => true])
            ->create();
    }

    public function down(): void
    {
        $this->table('users')->drop()->save();
    }
}
```

修改已存在的表并执行原生 SQL：

```php
public function up(): void
{
    $this->table('users')
        ->addColumn('age', 'integer', ['default' => 0, 'after' => 'email'])
        ->renameColumn('name', 'nickname')
        ->update();

    $this->execute('UPDATE users SET age = :age WHERE age IS NULL', ['age' => 18]);
}

public function down(): void
{
    $this->table('users')
        ->removeColumn('age')
        ->renameColumn('nickname', 'name')
        ->update();
}
```

- `$this->table($name)` 支持 `create()` / `update()` / `save()` / `drop()` 等 Table 操作。
- 查询使用 `$this->execute(string $sql, array $params = []): int` 或 `$this->query(string $sql, array $params = []): mixed`。
- 需要原生 PDO 时使用 `$this->getAdapter()->getConnection()`。
- 使用 `--style=change` 时只实现 `change(): void`，迁移可逆操作由 Phinx 自动生成反向步骤。
- 日期时间参数可直接传入 `DateTimeInterface`，会格式化为 `Y-m-d H:i:s`。

## 编写种子

```php
<?php

declare(strict_types=1);

namespace Database\Seeds;

use Larmias\Database\Migration\Seed\AbstractSeed;

class UserSeeder extends AbstractSeed
{
    public function run(): void
    {
        $this->table('users')->insert([
            ['name' => 'Alice', 'email' => 'alice@example.com'],
            ['name' => 'Bob', 'email' => 'bob@example.com'],
        ])->save();
    }
}
```

## 与 Phinx 的差异

- 命名空间由 `Phinx\` 改为 `Larmias\Database\Migration\`。
- 删除 CakePHP 查询构造器 API：`getQueryBuilder`、`getSelectBuilder`、`getInsertBuilder`、`getUpdateBuilder`、`getDeleteBuilder`、`getDecoratedConnection` 均不存在。
- 删除 `SqlServerAdapter`、`PhinxApplication`、`ListAliases` 以及 YAML / JSON / PHP 旧配置文件加载，配置统一来自 `config/migration.php` 与 `config/database.php`。
- 命令改由 `Larmias\Command\Command` 承载，名称改为 `migrate:run`、`migrate:rollback`、`migrate:status`、`migrate:create`、`migrate:init`、`migrate:breakpoint`、`migrate:test`、`seed:create`、`seed:run`（不再提供 `phinx` 入口）。
- 版本表默认名由 `phinxlog` 改为 `migrations`。
- 默认迁移模板为 `up_down`。
- Adapter 直接持有 PDO 连接，不走 larmias 数据库连接池；表前缀通过配置映射到环境 `table_prefix` 与版本表名。
