# 分页组件

分页组件（`larmias/paginator`）提供数据分页与 HTML 页码渲染，内置 Bootstrap 样式驱动，支持简单分页（无总数）与完整分页。

## 安装

```bash
composer require larmias/paginator
```

`PaginatorServiceProvider` 用 `bindIf` 绑定 `PaginatorInterface` → `Paginator`，并在启动时注册页码与路径解析器（从当前请求的 query / body / path 自动取值）。组件无配置文件。

## 创建分页

`Paginator::make()` 返回 `PaginatorInterface`，默认实现是 `Larmias\Paginator\Driver\Bootstrap`：

```php
use Larmias\Paginator\Paginator;
use Larmias\Collection\Collection;

$paginator = Paginator::make($items, 15);                    // 数组，页码自动解析
$paginator = Paginator::make(Collection::make($items), 15);  // 集合
$paginator = Paginator::make($items, 15, 2, 100);            // 显式页码与总数
```

完整签名 `make(array|CollectionInterface $items, int $listRows, int $currentPage = 1, ?int $total = null, bool $simple = false, array $options = []): PaginatorInterface`。当前页超出最大页数时会被**收敛到最后一页**（无数据时为 1）。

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
| `render(): string` | 渲染分页 HTML |
| `toArray(): array` | 转为数组 |

```php
$paginator = Paginator::make($items, 15, 2, 100);
$paginator->currentPage();   // 2
$paginator->listRows();      // 15
$paginator->lastPage();      // 7
$paginator->total();         // 100

$paginator->each(function ($item, $key) {
    // 回调返回 false 可中断遍历；非对象元素会被回调返回值替换
});
```

`Paginator` 还可 `foreach` 遍历、`count()`、`json_encode()`、`(string)$paginator`（等价 `render()`），并支持数组式访问（`$paginator[0]`）。未知方法会转发到底层集合；集合方法返回集合时会回写数据并返回分页器本身。

`toArray()` 返回 `total` / `per_page` / `current_page` / `last_page` / `data`；简单分页下 `total` 与 `last_page` 为 `null`（不抛异常）。

## 渲染分页 HTML

`render()` 由默认驱动 `Bootstrap` 实现：

- 完整分页：`<ul class="pagination">`，含上一页、页码链接、下一页；
- 简单分页：`<ul class="pager">`，只含上一页与下一页；
- `hasPages()` 为 `false` 时返回空字符串。

```php
echo $paginator->render();
// 或
echo (string)$paginator;
```

需要定制样式时可继承 `Bootstrap`，覆写 `render()`、`getPreviousButton()`、`getNextButton()`、`getLinks()`、`getUrlLinks()` 等方法。

::: warning 方法名
分页器没有 `hasMore()`、`previousPageUrl()` / `nextPageUrl()`。是否有更多页用 `hasPages()`；上一页 / 下一页由 `Bootstrap` 渲染为 HTML 按钮，不提供单独的 URL getter。需要页码 URL 数组时用 `getUrlRange(int $start, int $end): array`（返回 `页码 => URL`）。
:::

## 分页选项

`make()` 第六参数为选项数组，默认值：`var_page=page`、`path=/`、`query=[]`、`fragment=''`：

```php
$paginator = Paginator::make($items, 15, 1, 100, false, [
    'path' => '/users',
    'var_page' => 'p',       // 页码查询参数名
]);
```

`path` 支持 `[PAGE]` 占位符，此时页码直接替换进路径，不再附加页码查询参数（如 `/page/[PAGE]` → `/page/3`）。

运行时可追加查询参数与锚点，均返回 `PaginatorInterface` 可链式调用：

```php
$paginator->appends(['status' => 'active', 'sort' => 'name']);
$paginator->fragment('comments');
```

`appends()` 会忽略与 `var_page` 同名的键，避免覆盖页码参数。

### 页码与路径解析

- `Paginator::getCurrentPage(string $varPage = 'page', int $default = 1): int`：无自定义解析器时返回 `$default`。
- `Paginator::getCurrentPath(string $default = '/'): string`：无自定义解析器时返回 `$default`。

`PaginatorServiceProvider` 已注册默认解析器：页码从上下文中的 `ServerRequestInterface` 的 query 与 parsed body 取 `page`（须为正整数，否则为 1）；路径取请求 URI 的 path；无请求时分别为 `1` 和 `/`。

可自行覆盖：

```php
Paginator::currentPageResolver(function (string $varPage) {
    return (int)($_GET[$varPage] ?? 1);
});
Paginator::currentPathResolver(function () {
    return '/custom/path';
});
```

## 简单分页

简单分页不统计总数，改为「多取一条」判断是否还有下一页：

```php
$paginator = Paginator::make($items, 15, 1, null, true);  // total=null，simple=true
$paginator->hasPages();
```

此模式适合大数据量下避免 `COUNT(*)`；但 `total()` / `lastPage()` 不可用（抛 `DomainException`）。

## 自定义分页器

`Paginator::maker(Closure)` 注册全局构造器，此后 `make()` 都返回自定义实现：

```php
use Larmias\Contracts\PaginatorInterface;
use Larmias\Paginator\Paginator;

Paginator::maker(function ($items, $listRows, $currentPage, $total, $simple, $options): PaginatorInterface {
    return new CustomPaginator($items, $listRows, $currentPage, $total, $simple, $options);
});
```

自定义实现可继承 `Larmias\Paginator\Paginator`（需实现 `render()`），或直接实现 `PaginatorInterface`；渲染器可继承 `Bootstrap` 覆写相关方法。

## 数据库分页示例

组合 [数据库](./database.md) 查询构造器：

```php
$perPage = 15;
$currentPage = \Larmias\Paginator\Paginator::getCurrentPage();

// 查询构造器直接提供 paginate()，返回 PaginatorInterface
$paginator = Db::table('users')->paginate($perPage);

return [
    'list' => $paginator->items(),
    'total' => $paginator->total(),
    'page' => $paginator->currentPage(),
];
```

`Db` 门面与模型 API 以 [数据库](./database.md) 文档为准；控制器返回值按你的响应封装方式构造（参见 [响应](../net/http/response.md)）。
