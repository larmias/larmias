# 分页组件

分页组件提供了数据分页功能，支持多种分页样式，包括简单分页和完整分页。

## 安装与配置

### 安装

```bash
composer require larmias/paginator
```


## 基本使用

### 创建分页

```php
use Larmias\Contracts\PaginatorInterface;

// 创建分页
$paginator = Paginator::make($items, $perPage, $currentPage, $total);

// 获取分页数据
$items = $paginator->items();
```

### 使用集合创建分页

```php
use Larmias\Contracts\PaginatorInterface;
use Larmias\Collection\Collection;

// 使用集合创建分页
$collection = Collection::make($items);
$paginator = Paginator::make($collection, $perPage, $currentPage, $total);
```

## 分页信息

### 获取分页信息

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, $total);

// 获取当前页
$currentPage = $paginator->currentPage();

// 获取每页数量
$perPage = $paginator->listRows();

// 获取总页数
$lastPage = $paginator->lastPage();

// 获取总记录数
$total = $paginator->total();

// 获取当前页数据
$items = $paginator->items();
```

### 检查分页状态

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, $total);

// 是否有更多页
$hasMore = $paginator->hasMore();

// 是否可以分页
$hasPages = $paginator->hasPages();

// 是否为空
$isEmpty = $paginator->isEmpty();
```

## 分页链接

### 获取分页链接

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, $total);

// 渲染分页 HTML
$html = $paginator->render();

// 获取上一页 URL
$previousUrl = $paginator->previousPageUrl();

// 获取下一页 URL
$nextUrl = $paginator->nextPageUrl();
```

### 获取页码范围

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, $total);

// 获取页码范围链接
$urls = $paginator->getUrlRange(1, 5);
```

## 简单分页

### 创建简单分页

```php
use Larmias\Contracts\PaginatorInterface;

// 创建简单分页
$paginator = Paginator::make($items, $perPage, $currentPage, null, true);

// 简单分页不支持 total() 和 lastPage()
```

### 简单分页信息

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, null, true);

// 获取当前页
$currentPage = $paginator->currentPage();

// 获取每页数量
$perPage = $paginator->listRows();

// 是否有更多页
$hasMore = $paginator->hasMore();

// 获取当前页数据
$items = $paginator->items();
```

## 分页选项

### 设置分页路径

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, $total, false, [
    'path' => '/users',
]);
```

### 添加查询参数

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, $total, false, [
    'query' => [
        'status' => 'active',
        'role' => 'admin',
    ],
]);

// 添加查询参数
$paginator->appends(['sort' => 'name']);
```

### 设置 URL 锚点

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, $total, false, [
    'fragment' => 'comments',
]);

// 设置 URL 锚点
$paginator->fragment('comments');
```

## 自定义分页

### 自定义分页样式

```php
namespace App\Paginator;

use Larmias\Paginator\Paginator;

class CustomPaginator extends Paginator
{
    public function render(): string
    {
        if (!$this->hasPages()) {
            return '';
        }
        
        return sprintf(
            '<div class="pagination">%s %s %s</div>',
            $this->getPreviousButton(),
            $this->getLinks(),
            $this->getNextButton()
        );
    }
    
    protected function getPreviousButton(): string
    {
        if ($this->currentPage() <= 1) {
            return '<span class="disabled">上一页</span>';
        }
        
        return sprintf('<a href="%s">上一页</a>', $this->url($this->currentPage() - 1));
    }
    
    protected function getNextButton(): string
    {
        if (!$this->hasMore()) {
            return '<span class="disabled">下一页</span>';
        }
        
        return sprintf('<a href="%s">下一页</a>', $this->url($this->currentPage() + 1));
    }
    
    protected function getLinks(): string
    {
        $html = '';
        
        for ($i = 1; $i <= $this->lastPage(); $i++) {
            if ($i == $this->currentPage()) {
                $html .= sprintf('<span class="current">%d</span>', $i);
            } else {
                $html .= sprintf('<a href="%s">%d</a>', $this->url($i), $i);
            }
        }
        
        return $html;
    }
}
```

### 使用自定义分页

```php
use App\Paginator\CustomPaginator;

Paginator::maker(function ($items, $listRows, $currentPage, $total, $simple, $options) {
    return new CustomPaginator($items, $listRows, $currentPage, $total, $simple, $options);
});

$paginator = Paginator::make($items, $perPage, $currentPage, $total);
```

## 高级用法

### 数据库分页

```php
use Larmias\Contracts\PaginatorInterface;

// 使用数据库查询分页
$total = DB::table('users')->count();
$items = DB::table('users')
    ->offset(($currentPage - 1) * $perPage)
    ->limit($perPage)
    ->get();

$paginator = Paginator::make($items, $perPage, $currentPage, $total);
```

### Eloquent 分页

```php
use Larmias\Contracts\PaginatorInterface;

// 使用 Eloquent 模型分页
$total = User::count();
$items = User::offset(($currentPage - 1) * $perPage)
    ->limit($perPage)
    ->get();

$paginator = Paginator::make($items, $perPage, $currentPage, $total);
```

### 集合操作

```php
use Larmias\Contracts\PaginatorInterface;

$paginator = Paginator::make($items, $perPage, $currentPage, $total);

// 遍历分页数据
$paginator->each(function ($item, $key) {
    echo $item->name . "\n";
});

// 转换为数组
$array = $paginator->toArray();

// 转换为 JSON
$json = json_encode($paginator);
```

## 实际应用

### 用户列表分页

```php
use Larmias\Contracts\PaginatorInterface;

public function index(Request $request)
{
    $perPage = $request->input('per_page', 15);
    $currentPage = $request->input('page', 1);
    
    $total = User::count();
    $items = User::offset(($currentPage - 1) * $perPage)
        ->limit($perPage)
        ->get();
    
    $paginator = Paginator::make($items, $perPage, $currentPage, $total);
    
    return view('users.index', [
        'users' => $paginator,
    ]);
}
```

### API 分页响应

```php
use Larmias\Contracts\PaginatorInterface;

public function index(Request $request)
{
    $perPage = $request->input('per_page', 15);
    $currentPage = $request->input('page', 1);
    
    $total = User::count();
    $items = User::offset(($currentPage - 1) * $perPage)
        ->limit($perPage)
        ->get();
    
    $paginator = Paginator::make($items, $perPage, $currentPage, $total);
    
    return response()->json($paginator->toArray());
}
```

### 搜索结果分页

```php
use Larmias\Contracts\PaginatorInterface;

public function search(Request $request)
{
    $query = $request->input('q');
    $perPage = $request->input('per_page', 15);
    $currentPage = $request->input('page', 1);
    
    $total = User::where('name', 'like', "%{$query}%")->count();
    $items = User::where('name', 'like', "%{$query}%")
        ->offset(($currentPage - 1) * $perPage)
        ->limit($perPage)
        ->get();
    
    $paginator = Paginator::make($items, $perPage, $currentPage, $total, false, [
        'query' => ['q' => $query],
    ]);
    
    return view('search.results', [
        'results' => $paginator,
        'query' => $query,
    ]);
}
```