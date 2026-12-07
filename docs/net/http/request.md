# HTTP 请求

## 获取查询参数

```php
<?php

// 获取所有查询参数
$queryParams = $request->query();

// 获取单个查询参数
$name = $request->query('name');
$age = $request->query('age', 18); // 带默认值
```

## 获取 POST 数据

```php
<?php

// 获取所有POST数据
$postData = $request->post();

// 获取单个POST参数
$username = $request->post('username');
$password = $request->post('password', ''); // 带默认值
```

## 获取路由参数

```php
<?php

// 获取所有路由参数
$routeParams = $request->route();

// 获取单个路由参数
$id = $request->route('id');
$name = $request->route('name', 'guest'); // 带默认值
```

## 获取输入数据

```php
<?php

// 获取所有输入数据（包含GET、POST、路由参数）
$all = $request->all();

// 获取指定键的值
$email = $request->input('email');

// 获取多个指定键的值
$data = $request->inputs(['username', 'email', 'password']);
```

## 获取上传文件

```php
<?php

// 获取所有上传文件
$files = $request->file();

// 获取单个上传文件
$avatar = $request->file('avatar');

// 检查文件是否存在
if ($request->hasFile('avatar')) {
    $file = $request->file('avatar');
    // 处理文件
}
```

## 获取请求头

```php
<?php

// 获取所有请求头
$headers = $request->header();

// 获取单个请求头
$contentType = $request->header('Content-Type');
$userAgent = $request->header('User-Agent', 'Unknown'); // 带默认值
```

## 获取 Cookie

```php
<?php

// 获取所有Cookie
$cookies = $request->cookie();

// 获取单个Cookie
$sessionId = $request->cookie('session_id');
$theme = $request->cookie('theme', 'light'); // 带默认值

// 检查Cookie是否存在
if ($request->hasCookie('user_id')) {
    $userId = $request->cookie('user_id');
}
```

## 获取服务器参数

```php
<?php

// 获取服务器参数
$serverInfo = $request->server();

// 获取单个服务器参数
$host = $request->server('HTTP_HOST');
$method = $request->server('REQUEST_METHOD');
```

## 请求方法判断

```php
<?php

// 判断请求方法
if ($request->isMethod('GET')) {
    // 处理GET请求
}

if ($request->isMethod('POST')) {
    // 处理POST请求
}

if ($request->isMethod('PUT')) {
    // 处理PUT请求
}
```

## 获取路径信息

```php
<?php

// 获取当前路径
$path = $request->path(); // 如：/users/profile

// 获取路径信息
$pathInfo = $request->getPathInfo(); // 如：/users/profile
```

## 获取 URL 信息

```php
<?php

// 获取URL（不含查询字符串）
$url = $request->url(); // 如：http://example.com/users/profile

// 获取完整URL（含查询字符串）
$fullUrl = $request->fullUrl(); // 如：http://example.com/users/profile?tab=settings
```

## 检查输入是否存在

```php
<?php

// 检查单个输入是否存在
if ($request->has('email')) {
    $email = $request->input('email');
}

// 检查多个输入是否都存在
if ($request->has(['username', 'password'])) {
    // 处理登录
}
```

## 动态属性访问

```php
<?php

// 通过属性访问请求参数
$name = $request->name; // 等同于 $request->input('name')
$age = $request->age; // 等同于 $request->input('age')
```
