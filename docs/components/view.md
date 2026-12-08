# 视图引擎组件

视图引擎组件（`larmias/view`）提供模板渲染能力，内置 Blade 驱动（Laravel Blade 的精简移植），支持模板继承、区块、组件、包含、栈等核心语法。

## 安装与配置

```bash
composer require larmias/view
```

`ViewServiceProvider` 用 `bindIf` 绑定 `ViewInterface` → `View`，并注册配置发布。发布后的 `config/view.php`：

```php
return [
    'driver' => \Larmias\View\Driver\Blade::class,
    'view_path' => null,        // 模板路径，字符串或数组；构造时统一为数组
    'tpl_cache' => true,        // 是否启用编译缓存
    'tpl_begin' => '{{',
    'tpl_end' => '}}',
    'tpl_raw_begin' => '{!!',
    'tpl_raw_end' => '!!}',
    'view_cache_path' => null,  // 编译缓存目录
    'view_suffix' => 'php',     // 模板后缀，字符串或数组；构造时统一为数组
];
```

| 配置 | 说明 |
| --- | --- |
| `driver` | 视图驱动类，需实现 `ViewInterface`；默认 `Blade` |
| `view_path` | 模板搜索路径，可用 `addLocation()` 追加 |
| `view_suffix` | 模板后缀，同样在构造时统一为数组 |
| `tpl_cache` / `view_cache_path` | 编译缓存开关与目录；为 `null` 时不写缓存文件 |
| `tpl_begin` / `tpl_end` | 普通输出标签定界符（**转义输出**） |
| `tpl_raw_begin` / `tpl_raw_end` | 原样输出标签定界符 |

命名空间默认不在配置里，需运行时通过 `addNamespace()` 添加。

## 基本使用

从容器取 `ViewInterface`（或 `View`）：

```php
use Larmias\Contracts\ViewInterface;

/** @var ViewInterface $view */
$view = $container->get(ViewInterface::class);

$html = $view->render('welcome', ['name' => 'World']);
$html = $view->render('user.profile', ['user' => $user, 'title' => '用户资料']);
```

`View` 的方法：

| 方法 | 说明 |
| --- | --- |
| `render(string $path, array $vars = []): string` | 渲染模板，转发到当前驱动 |
| `with(array|string $name, mixed $value = null): ViewInterface` | 绑定变量（数组或键值对），转发到驱动 |
| `addLocation(string $location): void` | 追加模板搜索路径 |
| `addNamespace(string $namespace, array|string $hints): void` | 注册命名空间 |
| `driver(): ViewInterface` | 取当前驱动实例（按驱动类缓存在上下文中） |

`with()` 可链式调用；未知方法转发到驱动，`withXxx()` 形式会转成 `with('xxx', 值)`。渲染后驱动会清空已绑定变量，因此每次 `render()` 需重新 `with()` 或通过第二参数传入：

```php
$html = $view->with('name', 'John')->with('age', 25)->render('profile');
$html = $view->with(['name' => 'John', 'age' => 25])->render('profile');
$html = $view->render('profile', ['name' => 'John']);
```

## Blade 模板语法

### 输出

```blade
{{ $name }}              {{-- 转义输出：经 e() 处理 --}}
{!! $content !!}         {{-- 原样输出，不转义 --}}
{{ $name or 'Guest' }}   {{-- 默认值：变量未设置时用右侧值 --}}
```

转义使用组件自带的 `e()` 函数（`htmlentities`，`ENT_QUOTES`、`UTF-8`、不重复转义已有实体）。

::: warning 三花括号不可用
Laravel 的三花括号写法在本组件**无法正确编译**：默认 `tpl_begin/tpl_end` 被注册为转义标签后，三花括号会被解析成错误的 PHP。需要转义就用双花括号标签，原样输出用原样输出标签（`{!! !!}`）。
:::

### 控制结构

```blade
@if ($user->isAdmin)
    <p>管理员</p>
@elseif ($user->isModerator)
    <p>版主</p>
@else
    <p>普通用户</p>
@endif

@unless($condition) ... @endunless

@for ($i = 0; $i < 10; $i++) ... @endfor
@foreach ($users as $user) ... @endforeach
@forelse ($users as $user) ... @empty ... @endforelse
@while ($condition) ... @endwhile
```

`@foreach` 内可用 `$loop` 变量（`first` / `last` / `iteration` 等）。

::: warning `@break` / `@continue` 与独立 `@empty` 不可用
- `@break` / `@continue` 当前编译结果有误（生成非法 PHP），请勿使用；可用普通 PHP 语句 `<?php break; ?>` 代替。
- `@empty` 只是 `@forelse` 的空分支，**没有**独立的 `@empty($records) ... @endempty` 写法，`@endempty` 不会被编译。
:::

### 模板继承与区块

```blade
{{-- layouts/app.blade.php --}}
<!DOCTYPE html>
<html>
<head><title>@yield('title', '默认标题')</title>@stack('styles')</head>
<body>
    @yield('content')
    @stack('scripts')
</body>
</html>
```

```blade
{{-- home.blade.php --}}
@extends('layouts.app')
@section('title', '首页')
@section('content')
    <h1>欢迎</h1>
@endsection
@push('styles')<link rel="stylesheet" href="/css/home.css">@endpush
```

其他区块指令：`@show`、`@append`、`@overwrite`、`@stop`。

### 组件、包含与注释

```blade
{{-- components/alert.blade.php --}}
<div class="alert alert-{{ $type }}">{{ $slot }}</div>

{{-- 使用 --}}
@component('components.alert', ['type' => 'success'])
    操作成功！
@slot('title') 标题 @endslot
@endcomponent

@include('header')
@include('user.profile', ['user' => $user])

{{-- 这段不会输出到页面 --}}
```

另有 `@each('view', $items, 'item')` 用于循环渲染子视图。

### 自定义指令

`BladeCompiler::directive(string $name, callable $handler)` 注册自定义指令：

```php
use Larmias\View\Driver\Blade\Compilers\BladeCompiler;

/** @var BladeCompiler $blade */
$blade = $container->get(BladeCompiler::class);

$blade->directive('datetime', function ($expression) {
    return "<?php echo date('Y-m-d H:i:s', {$expression}); ?>";
});
```

```blade
@datetime($timestamp)
```

::: warning 指令范围
本驱动是 Laravel Blade 的**精简移植**，不支持 `@auth` / `@guest` / `@csrf` / `@method` / `@error` 等框架专属指令（未识别的指令会原样输出），也没有 `BladeCompiler::if()` 自定义条件指令方法。
:::

## 命名空间

```php
$view->addNamespace('admin', '/path/to/views/admin');
$view->addNamespace('frontend', ['/path/one', '/path/two']);  // 多个搜索路径

$html = $view->render('admin::dashboard');
```

模板内也可用 `@include('admin::header')` / `@extends('frontend::layouts.app')`。

## 自定义驱动

视图驱动需实现 `ViewInterface`（`render()` / `with()` / `addLocation()` / `addNamespace()`）。可继承 `Larmias\View\Driver\Driver` 基类，它提供 `with()` 的变量保存与 `initialize()` 注入钩子；然后修改配置中的 `driver` 为自定义类。

## 辅助函数

组件通过 Composer `files` 自动加载 `Larmias\View\Driver\Blade\helpers.php`，只提供两个函数：

- `e(string $value): string` —— HTML 转义；
- `array_except(array $array, array|string $keys): array` —— 排除指定键。

模板中不存在 Laravel 的 `url()` / `route()` / `asset()` / `csrf_field()` / `old()` / `auth()` / `session()` / `request()` / `__()` 等全局函数；需要时请在应用中自行定义并注入模板变量。
