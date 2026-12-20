# larmias/database-migration

数据库迁移与数据填充组件，基于 [cakephp/phinx](https://github.com/cakephp/phinx) `0.16.12`（MIT）fork 并适配 larmias 框架。

## 相对上游的调整

- 命名空间由 `Phinx\` 改为 `Larmias\Database\Migration\`。
- 删除 CakePHP 查询构造器相关 API（`getQueryBuilder`、`getSelectBuilder`、`getInsertBuilder`、`getUpdateBuilder`、`getDeleteBuilder`、`getDecoratedConnection`），迁移中可使用 `$this->execute($sql, $params)`、`$this->query($sql, $params)`，需要原生 PDO 时使用 `$this->getAdapter()->getConnection()`。
- 删除 `SqlServerAdapter`、`PhinxApplication`、`ListAliases` 以及 YAML/JSON/PHP 配置文件加载；配置统一由 larmias `config/migration.php` + `config/database.php` 桥接生成。
- 命令由 `Larmias\Command\Command` 承载，统一使用 `migrate:*` 与 `seed:*` 命名。
- 版本表默认名由 `phinxlog` 改为 `migrations`。
- 默认迁移模板为 `up_down`（可用 `--style=change` 或配置 `template` 切换）。
- Adapter 直接持有 PDO，不使用 larmias 连接池。

## 命令

| 命令 | 说明 |
| --- | --- |
| `migrate:init` | 创建迁移/种子目录 |
| `migrate:create` | 生成迁移文件 |
| `migrate:run` | 执行迁移 |
| `migrate:rollback` | 回滚迁移 |
| `migrate:status` | 查看迁移状态（text/json） |
| `migrate:breakpoint` | 管理断点 |
| `migrate:test` | 校验配置与数据库连通性 |
| `seed:create` | 生成种子文件 |
| `seed:run` | 执行种子，`-s` 支持短类名或完整类名 |

## 配置

运行 `vendor:publish` 发布 `config/migration.php`，连接配置沿用 `config/database.php`。

- `MIGRATION_ENVIRONMENT` 可覆盖默认数据库连接（兼容旧 `PHINX_ENVIRONMENT`）。
- SQLite 文件路径相对应用根目录解析，按原样使用，不自动追加 `.sqlite3` 后缀。
- 启用表前缀后，版本表与业务表都会带前缀（默认版本表名 `migrations`）。
- `migrate:status -f json` 的 stdout 为纯 JSON，提示信息输出到 stderr。

## 许可

保留上游 MIT 版权声明，见同目录 `LICENSE`。
