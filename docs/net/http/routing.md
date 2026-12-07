# 路由

## 基本路由

### GET 路由

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::get('/', function () {
    return 'Hello World';
});

Router::get('/users', 'UserController@index');

Router::get('/users/{id}', function ($id) {
    return "User ID: {$id}";
});
```

### POST 路由

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::post('/users', 'UserController@store');

Router::post('/login', function () {
    return 'Login successful';
});
```

### PUT 路由

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::put('/users/{id}', 'UserController@update');
```

### DELETE 路由

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::delete('/users/{id}', 'UserController@destroy');
```

### PATCH 路由

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::patch('/users/{id}', 'UserController@patch');
```

### HEAD 路由

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::head('/health', function () {
    return '';
});
```

## 路由分组

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::group('/api', function () {
    Router::get('/users', 'UserController@index');
    Router::post('/users', 'UserController@store');
    Router::get('/users/{id}', 'UserController@show');
});
```

## 路由前缀

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::group(function () {
    Router::get('/dashboard', 'Admin\DashboardController@index');
    Router::get('/users', 'Admin\UserController@index');
})->prefix('/admin');
```

## 路由中间件

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::group(function () {
    Router::get('/dashboard', 'DashboardController@index');
    Router::get('/profile', 'ProfileController@index');
})->middleware('auth');

Router::middleware(['auth', 'admin'])->group(function () {
    Router::get('/admin/users', 'Admin\UserController@index');
});
```

## 路由命名空间

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::group(function () {
    Router::get('/users', 'UserController@index');
    Router::get('/posts', 'PostController@index');
})->namespace('Admin');
```

## 组合使用

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::prefix('/api')
    group(function () {
        Router::get('/users', 'UserController@index');
        Router::post('/users', 'UserController@store');
        Router::get('/users/{id}', 'UserController@show');
        Router::put('/users/{id}', 'UserController@update');
        Router::delete('/users/{id}', 'UserController@destroy');
    })->prefix('/api')
    ->middleware('auth')
    ->namespace('Api');
```

## 多服务器路由

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::addServer('websocket', function () {
    Router::get('/ws', 'WebSocketController@index');
});

Router::addServer('http', function () {
    Router::get('/', 'HomeController@index');
});
```

## 获取路由实例

```php
<?php

use Larmias\HttpServer\Routing\Router;

$router = Router::getRouter();

$router->get('/custom', function () {
    return 'Custom route';
});
```

## 获取指定服务器的路由

```php
<?php

use Larmias\HttpServer\Routing\Router;

$websocketRouter = Router::getRouter('websocket');
$httpRouter = Router::getRouter('http');
```
