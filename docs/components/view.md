# 视图引擎组件

视图引擎组件（`larmias/view`）提供模板渲染能力，内置 Blade 驱动（Laravel Blade 的精简移植），支持模板继承、区块、组件、包含、栈等核心语法。

## 安装与配置

```bash
composer require larmias/view
```

`ViewServiceProvider` 注册配置发布。发布后的 `config/view.php`：

```php
return [
    'driver' => \Larmias\View\Driver\Blade::class,
    'view_path' => null,        // 模板路径，字符串或数组；构造时会统一为数组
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
| `driver` | 视图驱动类，需实现驱动契约；默认 `Blade` |
| `view_path` | 模板搜索路径。`View` 构造时若是字符串会转为数组，可再用 `addLocation()` 追加 |
| `view_suffix` | 模板后缀，同样在构造时统一为数组 |
| `tpl_cache` / `view_cache_path` | 编译缓存开关与目录；依赖 `view_cache_path` 可写 |
| `tpl_*` | 输出标签定界符，交给 Blade 编译器 |

命名空间不带在默认配置里，需运行时通过 `addNamespace()` 添加。

## 基本使用

从容器取 `Larmias\View\View`：

```php
use Larmias\View\View;

/** @var View $view */
$view = $container->get(View::class);

// 渲染模板，第二参传入变量
$html = $view->render('welcome', ['name' => 'World']);
$html = $view->render('user.profile', ['user' => $user, 'title' => '用户资料']);
```

`View` 的方法：

| 方法 | 说明 |
| --- | --- |
| `render(string $path, array $vars = []): string` | 渲染模板，转发到当前驱动 |
| `with(array|string $name, mixed $value = null): ViewInterface` | 绑定变量（可传数组或键值对），转发到驱动 |
| `addLocation(string $location): void` | 追加模板搜索路径 |
| `addNamespace(string $namespace, array|string $hints): void` | 注册命名空间 |
| `driver(): ViewInterface` | 取当前驱动实例（按 driver 类缓存在上下文中） |

`with()` 可链式调用；`__call()` 会把未知方法转发到驱动，并处理 `withXxx()` 形式的调用（如 `$view->withName('John')`）。

```php
$html = $view->with('name', 'John')->with('age', 25)->render('profile');
$html = $view->with(['name' => 'John', 'age' => 25])->render('profile');
$html = $view->render('profile', ['name' => 'John']);
```

## Blade 模板语法

Blade 驱动支持以下核心指令（编译在 `BladeCompiler` 中）：

### 输出

```blade
{{ $name }}              {{-- 转义输出 --}}
{!! $content !!}         {{-- 不转义原样输出 --}}
{{{ $value }}}           {{-- 显式转义输出 --}}
{{ $name ?? 'Guest' }}   {{-- 默认值 --}}
```

转义使用组件自带的 `e()` 函数。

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
@empty($records) ... @endempty

@for ($i = 0; $i < 10; $i++) ... @endfor
@foreach ($users as $user) ... @endforeach
@forelse ($users as $user) ... @empty ... @endforelse
@while ($condition) ... @endwhile

@break
@continue
```

`@foreach` 内可用 `$loop` 变量（`first` / `last` / `iteration` 等，由 `Factory::addLoop()` 提供）。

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

### 组件与插槽

```blade
{{-- components/alert.blade.php --}}
<div class="alert alert-{{ $type }}">{{ $slot }}</div>

{{-- 使用 --}}
@component('components.alert', ['type' => 'success'])
    操作成功！
@endcomponent

@slot('title') 标题 @endslot
```

### 包含子视图

```blade
@include('header')
@include('user.profile', ['user' => $user])
```

### 注释

```blade
{{-- 这段不会输出到页面 --}}
```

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
本驱动是 Laravel Blade 的**精简移植**：支持上面的核心指令，**不支持** `@auth` / `@guest` / `@csrf` / `@method` / `@error` 等 Laravel 框架专属指令，也没有 `BladeCompiler::if()`（自定义条件指令）方法。需要类似功能请用自定义指令或直接写 PHP 表达式。
:::

## 命名空间

```php
$view->addNamespace('admin', '/path/to/views/admin');
$view->addNamespace('frontend', ['/path/one', '/path/two']);  // 多个搜索路径

$html = $view->render('admin::dashboard');
```

模板内也可用 `@include('admin::header')` / `@extends('frontend::layouts.app')`。

## 自定义驱动

视图驱动需实现 `ViewInterface`（`render()` / `with()` / `addLocation()` / `addNamespace()`）。参考 `Driver\Blade`：

- 通过 `initialize()` 或构造参数接收配置；
- `render(string $path, array $vars = []): string` 返回渲染后的字符串；
- 在配置 `driver` 中替换为自定义类。

## 辅助函数

组件自带的辅助函数定义在 `Larmias\View\Driver\Blade\helpers.php`，只有两个：

- `e(string $value): string` —— HTML 转义；
- `array_except(array $array, array|string $keys): array` —— 排除指定键。

::: warning
模板中不存在 Laravel 的 `url()` / `route()` / `asset()` / `csrf_field()` / `old()` / `auth()` / `session()` / `request()` / `__()` 等全局辅助函数。原文「辅助函数」整段属于 Laravel 文档内容，在本组件中不可用。需要时在应用里自行定义函数并注入模板变量。
:::
