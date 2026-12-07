# HTTP 响应

## JSON 响应

```php
<?php

// 返回JSON数据
return $response->json(['message' => 'Hello World']);

// 带字符集的JSON响应
return $response->json(['status' => 'success'], 'utf-8');

// 返回字符串作为JSON
return $response->json('{"name": "John", "age": 30}');
```

## XML 响应

```php
<?php

// 返回XML数据
return $response->xml(['user' => ['name' => 'John', 'age' => 30]]);

// 指定根节点的XML响应
return $response->xml(['users' => $userList], 'data');

// 带字符集的XML响应
return $response->xml($data, 'root', 'utf-8');
```

## 文本响应

```php
<?php

// 返回纯文本
return $response->raw('Hello World');

// 带字符集的文本响应
return $response->raw('Hello World', 'utf-8');
```

## HTML 响应

```php
<?php

// 返回HTML
return $response->html('<h1>Hello World</h1>');

// 带字符集的HTML响应
return $response->html('<h1>Hello World</h1>', 'utf-8');

// 返回视图内容
return $response->html(view('welcome', ['name' => 'John']));
```

## 文件响应

```php
<?php

// 返回文件内容
return $response->file('/path/to/file.pdf');

// 返回文件对象
return $response->file(new SplFileInfo('/path/to/image.jpg'));
```

## 文件下载

```php
<?php

// 下载文件
return $response->download('/path/to/file.pdf');

// 指定下载文件名
return $response->download('/path/to/file.pdf', 'document.pdf');

// 下载文件对象
return $response->download(new SplFileInfo('/path/to/report.xlsx'), 'monthly-report.xlsx');
```

## 重定向

```php
<?php

// 默认302重定向
return $response->redirect('/login');

// 指定状态码的重定向
return $response->redirect('/dashboard', 301);

// 外部URL重定向
return $response->redirect('https://example.com');
```

## 设置 Cookie

```php
<?php

// 设置Cookie
$cookie = new Cookie('theme', 'dark', 3600);
return $response->withCookie($cookie);

// 设置多个Cookie
$response = $response->withCookie($cookie1);
return $response->withCookie($cookie2);
```

## 设置响应头

```php
<?php

// 设置单个响应头
return $response->withHeader('X-Custom-Header', 'value');

// 添加响应头（不覆盖已存在的）
return $response->withAddedHeader('X-Custom-Header', 'value');

// 移除响应头
return $response->withoutHeader('X-Custom-Header');
```

## 设置状态码

```php
<?php

// 设置状态码
return $response->withStatus(404);

// 设置状态码和原因短语
return $response->withStatus(404, 'Not Found');

// 常用状态码示例
return $response->withStatus(200); // OK
return $response->withStatus(201); // Created
return $response->withStatus(400); // Bad Request
return $response->withStatus(401); // Unauthorized
return $response->withStatus(403); // Forbidden
return $response->withStatus(404); // Not Found
return $response->withStatus(500); // Internal Server Error
```

## 服务器发送事件

```php
<?php

// 发送服务器发送事件
return $response->write('data chunk');

// 使用SSE（Server-Sent Events）
return $response->sse(function ($emitter) {
    $emitter->send(['event' => 'message', 'data' => 'Hello']);
    $emitter->send(['event' => 'update', 'data' => ['time' => time()]]);
});
```

## 组合使用

```php
<?php

// 组合多个响应方法
return $response
    ->withStatus(200)
    ->withHeader('Content-Type', 'application/json')
    ->json(['message' => 'Success']);

// 复杂响应示例
return $response
    ->withStatus(201)
    ->withHeader('Location', '/users/123')
    ->withCookie(new Cookie('user_id', '123', 3600))
    ->json(['id' => 123, 'name' => 'John']);
```
