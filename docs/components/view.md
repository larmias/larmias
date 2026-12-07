# 视图引擎组件

视图引擎组件提供了强大的模板渲染功能，支持多种模板引擎（如 Blade），包括模板继承、组件、指令等功能。

## 安装与配置

### 安装

```bash
composer require larmias/view
```

### 配置

在配置文件中设置视图引擎：

```php
// config/view.php
return [
    // 模板引擎驱动
    'driver' => \Larmias\View\Driver\Blade::class,
    
    // 视图路径
    'view_path' => [
        resource_path('views'),
    ],
    
    // 视图缓存路径
    'view_cache_path' => runtime_path('cache/views'),
    
    // 模板缓存
    'tpl_cache' => true,
    
    // 模板标签
    'tpl_begin' => '{{',
    'tpl_end' => '}}',
    'tpl_raw_begin' => '{!!',
    'tpl_raw_end' => '!!}',
    
    // 视图后缀
    'view_suffix' => ['blade.php', 'php'],
    
    // 命名空间
    'namespace' => [
        'admin' => resource_path('views/admin'),
        'frontend' => resource_path('views/frontend'),
    ],
];
```

## 基本使用

### 渲染视图

```php
use Larmias\View\View;

$view = $container->get(View::class);

// 渲染视图
$html = $view->render('welcome', ['name' => 'World']);

// 渲染视图（带数据）
$html = $view->render('user.profile', [
    'user' => $user,
    'title' => '用户资料',
]);
```

### 传递数据

```php
use Larmias\View\View;

$view = $container->get(View::class);

// 方法一：使用 with 方法
$html = $view->with('name', 'John')
              ->with('age', 25)
              ->render('profile');

// 方法二：使用数组
$html = $view->with([
    'name' => 'John',
    'age' => 25,
])->render('profile');

// 方法三：直接传递
$html = $view->render('profile', [
    'name' => 'John',
    'age' => 25,
]);
```

## Blade 模板语法

### 输出数据

```blade
{{-- 输出转义后的数据 --}}
{{ $name }}

{{-- 输出原始数据（不转义） --}}
{!! $content !!}

{{-- 输出默认值 --}}
{{ $name ?? 'Guest' }}

{{-- 输出表达式 --}}
{{ $user->name ?? 'Unknown' }}
```

### 控制结构

#### If 语句

```blade
@if ($user->isAdmin)
    <p>管理员</p>
@elseif ($user->isModerator)
    <p>版主</p>
@else
    <p>普通用户</p>
@endif

{{-- 存在检查 --}}
@isset($records)
    <p>记录存在</p>
@endisset

{{-- 空值检查 --}}
@empty($records)
    <p>没有记录</p>
@endempty

{{-- 认证检查 --}}
@auth
    <p>已登录</p>
@endauth

@guest
    <p>未登录</p>
@endguest
```

#### 循环

```blade
{{-- For 循环 --}}
@for ($i = 0; $i < 10; $i++)
    <p>当前值：{{ $i }}</p>
@endfor

{{-- Foreach 循环 --}}
@foreach ($users as $user)
    <p>{{ $user->name }}</p>
@endforeach

{{-- Forelse 循环 --}}
@forelse ($users as $user)
    <p>{{ $user->name }}</p>
@empty
    <p>没有用户</p>
@endforelse

{{-- While 循环 --}}
@while ($item = array_pop($items))
    <p>{{ $item }}</p>
@endwhile

{{-- 循环变量 --}}
@foreach ($users as $user)
    @if ($loop->first)
        <p>第一个用户</p>
    @endif
    
    @if ($loop->last)
        <p>最后一个用户</p>
    @endif
    
    <p>{{ $loop->iteration }}: {{ $user->name }}</p>
@endforeach
```

### 模板继承

#### 定义布局

```blade
{{-- resources/views/layouts/app.blade.php --}}
<!DOCTYPE html>
<html>
<head>
    <title>@yield('title', '默认标题')</title>
    @stack('styles')
</head>
<body>
    @yield('content')
    
    @stack('scripts')
</body>
</html>
```

#### 继承布局

```blade
{{-- resources/views/home.blade.php --}}
@extends('layouts.app')

@section('title', '首页')

@section('content')
    <h1>欢迎来到首页</h1>
    <p>这是首页内容</p>
@endsection

@push('styles')
    <link rel="stylesheet" href="/css/home.css">
@endpush

@push('scripts')
    <script src="/js/home.js"></script>
@endpush
```

### 组件

#### 定义组件

```blade
{{-- resources/views/components/alert.blade.php --}}
<div class="alert alert-{{ $type }}">
    {{ $slot }}
</div>
```

#### 使用组件

```blade
{{-- 使用组件 --}}
<x-alert type="success">
    操作成功！
</x-alert>

{{-- 带命名空间的组件 --}}
<x-admin.sidebar />

{{-- 动态组件 --}}
<x-dynamic-component :component="$componentName" />
```

#### 组件属性

```blade
{{-- 定义带属性的组件 --}}
<div class="card {{ $class ?? '' }}">
    <h2>{{ $title }}</h2>
    {{ $slot }}
</div>

{{-- 使用组件 --}}
<x-card title="卡片标题" class="shadow-lg">
    <p>卡片内容</p>
</x-card>
```

### 包含子视图

```blade
{{-- 包含视图 --}}
@include('header')

{{-- 包含视图并传递数据 --}}
@include('user.profile', ['user' => $user])

{{-- 条件包含 --}}
@includeWhen($user->isAdmin, 'admin.panel')

{{-- 包含第一个存在的视图 --}}
@includeFirst(['custom.header', 'header'])

{{-- 包含视图（如果存在） --}}
@includeIf('optional.section')
```

### 指令

#### 内置指令

```blade
{{-- CSRF 令牌 --}}
@csrf

{{-- 方法字段 --}}
@method('PUT')

{{-- 验证错误 --}}
@error('email')
    <p class="error">{{ $message }}</p>
@enderror

{{-- 翻译 --}}
{{ __('messages.welcome') }}

{{ __('messages.hello', ['name' => $name]) }}
```

#### 自定义指令

```php
use Larmias\View\Driver\Blade\Compilers\BladeCompiler;

$blade = $container->get(BladeCompiler::class);

// 简单指令
$blade->directive('datetime', function ($expression) {
    return "<?php echo date('Y-m-d H:i:s', {$expression}); ?>";
});

// 使用自定义指令
{{ datetime($timestamp) }}

// 条件指令
$blade->if('admin', function () {
    return auth()->check() && auth()->user()->isAdmin();
});

// 使用自定义条件指令
@admin
    <p>管理员内容</p>
@else
    <p>普通用户内容</p>
@endadmin
```

## 高级功能

### 视图组合器

```php
use Larmias\View\View;

$view = $container->get(View::class);

// 注册视图组合器
$view->composer('*', function ($view) {
    $view->with('currentUser', auth()->user());
});

// 为特定视图注册组合器
$view->composer('admin.*', function ($view) {
    $view->with('adminStats', getAdminStats());
});

// 使用类作为组合器
$view->composer('profile', ProfileComposer::class);

// 组合器类
class ProfileComposer
{
    public function compose($view)
    {
        $view->with('profile', Profile::find($view->getData()['userId']));
    }
}
```

### 视图创建器

```php
use Larmias\View\View;

$view = $container->get(View::class);

// 注册视图创建器
$view->creator('profile', function ($view) {
    $view->with('userId', request()->route('id'));
});

// 使用类作为创建器
$view->creator('profile', ProfileCreator::class);
```

### 命名空间

```php
use Larmias\View\View;

$view = $container->get(View::class);

// 添加视图路径
$view->addLocation(resource_path('views/custom'));

// 添加命名空间
$view->addNamespace('admin', resource_path('views/admin'));
$view->addNamespace('frontend', resource_path('views/frontend'));

// 使用命名空间渲染视图
$html = $view->render('admin::dashboard');
$html = $view->render('frontend::home');
```

### 模板中调用

```blade
{{-- 使用命名空间 --}}
@include('admin::header')

@extends('frontend::layouts.app')
```

## 辅助函数

### 常用辅助函数

```blade
{{-- 生成 URL --}}
{{ url('/path') }}
{{ route('route.name') }}
{{ action('Controller@method') }}

{{ asset('css/style.css') }}

{{-- 表单 --}}
{{ csrf_field() }}
{{ method_field('PUT') }}

{{ old('field_name') }}

{{ old('field_name', 'default_value') }}

{{-- 认证 --}}
{{ auth()->check() }}
{{ auth()->user()->name }}

{{-- 会话 --}}
{{ session('key') }}
{{ session()->get('key', 'default') }}

{{ session()->has('key') }}

{{-- 其他 --}}
{{ csrf_token() }}
{{ request()->path() }}
{{ request()->url() }}
```

### 自定义辅助函数

```php
// 在 helpers.php 中定义
if (!function_exists('format_date')) {
    function format_date($date)
    {
        return date('Y-m-d', strtotime($date));
    }
}

// 在模板中使用
{{ format_date($created_at) }}
```