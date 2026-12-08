# 分页组件

分页组件（`larmias/paginator`）提供数据分页与 HTML 页码渲染，内置 Bootstrap 样式驱动，支持简单分页（无总数）与完整分页。

## 安装

```bash
composer require larmias/paginator
```

`PaginatorServiceProvider` 在 `register()` 中绑定 `PaginatorInterface` → `Paginator`，在 `boot()` 中注册页码与路径解析器（从当前请求的 query/body/path 自动取页码和路径）。组件无配置文件。

## 创建分页

`Paginator::make()` 返回 `PaginatorInterface`，默认实现是 `Larmias\Paginator\Driver\Bootstrap`：

```php
use Larmias\Paginator\Paginator;

$paginator = Paginator::make(
    $items,        // array 或 CollectionInterface
    $perPage,      // 每页条数
    $currentPage,  // 当前页，默认 1；页面内可省略，由解析器从请求取
    $total,        // 总条数；简单分页传 null
    $simple,       // 是否简单分页，默认 false
    $options,      // 额外选项
);
```

```php
use Larmias\Collection\Collection;

$paginator = Paginator::make($items, 15);                    // 数组，页码自动解析
$paginator = Paginator::make(Collection::make($items), 15);  // 集合
$paginator = Paginator::make($items, 15, 2, 100);            // 显式页码与总数
```

`PaginatorInterface` 的方法：

| 方法 | 说明 |
| --- | --- |
| `items(): array` | 当前页数据数组 |
| `getCollection(): CollectionInterface` | 底层集合对象 |
| `currentPage(): int` | 当前页 |
| `listRows(): int` | 每页条数 |
| `total(): int` | 总条数；**简单分页下抛 `DomainException`** |
| `lastPage(): int` | 总页数；**简单分页下抛 `DomainException`** |
| `hasPages(): bool` | 是否需要分页（非首页或还有更多页） |
| `isEmpty(): bool` | 数据是否为空 |
| `count(): int` | 当前页数据条数 |
| `each(callable $callback): PaginatorInterface` | 遍历当前页数据 |
| `render(): string` | 渲染分页 HTML（由 Bootstrap 驱动实现） |
| `toArray(): array` | 转为数组 |

`Paginator` 还实现了 `IteratorAggregate`、`ArrayAccess`、`Countable`、`JsonSerializable`、`Stringable`：可 `foreach` 遍历、`count()`、`json_encode()`、`(string)$paginator`（等价于 `render()`）。`__call()` 会把未知方法转发到底层集合，集合方法返回集合时回写分页数据并返回分页器本身。

## 分页信息

```php
$paginator = Paginator::make($items, 15, 2, 100);

$paginator->currentPage();   // 2
$paginator->listRows();      // 15
$paginator->lastPage();      // 7
$paginator->total();         // 100
$paginator->count();         // 当前页条数
$paginator->hasPages();      // 是否需要显示分页
$paginator->isEmpty();

$paginator->each(function ($item, $key) {
    // 逐项处理
});
```

## 渲染分页 HTML

`render()` 由默认驱动 `Bootstrap` 实现，按是否简单分页输出不同结构：

- 完整分页：`<ul class="pagination">` 包含上一页、页码链接、下一页；
- 简单分页：`<ul class="pager">` 只含上一页与下一页；
- `hasPages()` 为 `false` 时返回空字符串。

```php
echo $paginator->render();
// 或
echo (string)$paginator;
```

`Bootstrap` 内部通过 `getUrlRange()` 生成页码链接，并提供 `getPreviousButton()` / `getNextButton()` / `getLinks()` 等受保护方法，可继承 `Bootstrap` 覆写这些方法定制样式。

::: warning 方法名
分页器**没有** `hasMore()` 方法、`previousPageUrl()` / `nextPageUrl()` 方法。是否有更多页由 `hasPages()` 体现；上一页/下一页由 `Bootstrap` 内部生成 HTML 按钮，不暴露单独的 URL getter。需要页码 URL 数组时用 `getUrlRange(int $start, int $end): array`（返回 `页码 => URL`）。
:::

## 分页选项

`make()` 的第 6 个参数为选项数组：

```php
$paginator = Paginator::make($items, 15, 1, 100, false, [
    'path' => '/users',     // 分页链接路径，默认取当前请求路径
]);
```

运行时可追加查询参数与锚点：

```php
$paginator->appends(['status' => 'active', 'sort' => 'name']);  // 附加查询参数
$paginator->fragment('comments');                              // 设置 URL 锚点
```

两者都返回 `PaginatorInterface`，可链式调用。

### 页码与路径解析

`PaginatorServiceProvider::boot()` 注册了两个全局解析器：

- `Paginator::currentPageResolver()`：默认从当前请求（上下文中 `ServerRequestInterface`）的 query 与 parsed body 中取 `page` 参数（必须为正整数，否则为 1）；无请求时为 1。
- `Paginator::currentPathResolver()`：默认取当前请求 URI 的 path；无请求时为 `/`。

可自定义解析逻辑：

```php
Paginator::currentPageResolver(function (string $varPage) {
    return (int)($_GET[$varPage] ?? 1);
});
Paginator::currentPathResolver(function () {
    return '/custom/path';
});
```

`Paginator::getCurrentPage()` / `getCurrentPath()` 可直接取当前解析结果。

## 简单分页

简单分页不查总数，用「多取一条」判断是否还有下一页：

```php
$paginator = Paginator::make($items, 15, 1, null, true);  // 第4参 total=null，第5参 simple=true
$paginator->hasPages();

// 注意：simple 模式下调用 total() / lastPage() 会抛 DomainException
```

此模式适合大数据量下避免 `COUNT(*)` 的场景。

## 自定义分页器

`Paginator::maker(Closure)` 注册全局构造器，此后 `make()` 都返回自定义实现：

```php
use Larmias\Contracts\PaginatorInterface;
use Larmias\Paginator\Paginator;

Paginator::maker(function ($items, $listRows, $currentPage, $total, $simple, $options): PaginatorInterface {
    return new CustomPaginator($items, $listRows, $currentPage, $total, $simple, $options);
});
```

自定义渲染器可继承 `Larmias\Paginator\Driver\Bootstrap`，覆写 `render()`、`getPreviousButton()`、`getNextButton()`、`getLinks()`、`getUrlLinks()` 等方法；也可直接实现 `PaginatorInterface`。

## 数据库分页示例

组合 [数据库](../components/database.md) 查询（注意 `Db` 门面与模型 API 以该篇为准）：

```php
$perPage = 15;
$currentPage = \Larmias\Paginator\Paginator::getCurrentPage();

$total = Db::table('users')->count();
$items = Db::table('users')
    ->page($currentPage, $perPage)
    ->get();

// 查询构造器也直接提供 paginate()，返回 PaginatorInterface
$paginator = Db::table('users')->paginate($perPage);

return [
    'list' => $paginator->items(),
    'total' => $paginator->total(),
    'page' => $paginator->currentPage(),
];
```

::: warning
原文示例中 `view()` / `response()` 等辅助函数在本框架中不存在，返回值请按你的控制器写法构造（参见 [响应](../net/http/response.md)）。`User::offset()/limit()` 等 ORM 方法请以 [数据库](../components/database.md) 文档的查询构造器为准。
:::
