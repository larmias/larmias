# 快速开始

Larmias 是一个常驻内存的 PHP 开发框架，支持 Swoole、WorkerMan 等多种运行引擎。

## 安装

```bash
# 创建项目
composer create-project larmias/larmias-app

# 进入项目目录
cd larmias-app
```

## 启动服务

```bash
# 前台启动
php bin/larmias start

# 守护进程方式启动
php bin/larmias start -d

# 停止 / 重载
php bin/larmias stop
php bin/larmias reload
```

::: tip
入口脚本由应用骨架 `larmias-app` 提供，本框架仓库本身不包含 `bin/` 目录。
:::

## 访问应用

启动成功后，默认可通过以下地址访问：

```
http://localhost:9501
```

端口由应用配置决定，可在 `config/server.php` 或 `.env` 中调整。

## 项目结构

```
larmias-app/
├── app/                 # 应用目录
│   ├── Controller/     # 控制器
│   ├── Model/          # 模型
│   └── Middleware/     # 中间件
├── config/              # 配置文件
├── public/              # 静态资源
├── routes/              # 路由定义
├── runtime/             # 运行时文件（pid、日志、服务发现缓存）
├── bin/                 # 命令行入口
└── composer.json
```

## 定义路由

路由通过 `Larmias\HttpServer\Routing\Router` 定义，通常写在 `routes/` 下的文件中。

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::get('/', function () {
    return 'Hello, Larmias!';
});

Router::get('/users/{id}', function ($id) {
    return "User ID: {$id}";
});
```

`Router` 还提供 `post()`、`put()`、`delete()`、`patch()`、`head()` 以及 `group()`、`prefix()`、`middleware()` 等分组能力，详见[路由](../net/http/routing.md)。

## 第一个控制器

控制器是普通的 PHP 类，通过注解声明路由（无需继承特定基类）。

```php
<?php

namespace App\Controller;

use Larmias\HttpServer\Annotation\AutoController;
use Larmias\HttpServer\Annotation\GetMapping;
use Larmias\HttpServer\Contracts\RequestInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;

#[AutoController(prefix: '/hello')]
class HelloController
{
    #[GetMapping('/index')]
    public function index(RequestInterface $request, ResponseInterface $response)
    {
        return $response->raw('Hello, Larmias!');
    }
}
```

- `#[AutoController(prefix: '/hello')]` 声明控制器路由前缀，`AutoController` 会扫描类方法自动生成路由；
- `#[GetMapping('/index')]` 把方法映射为 GET 路由；
- 请求/响应对象通过方法参数由容器注入，契约位于 `Larmias\HttpServer\Contracts`；
- `ResponseInterface` 提供 `raw()`、`html()`、`json()`、`xml()` 等输出方法。

处理器返回字符串时也会被核心中间件转换为响应，因此上面的例子也可以直接 `return 'Hello, Larmias!';`。

也可以不用注解，直接把控制器方法绑定到路由：

```php
Router::get('/hello/index', [HelloController::class, 'index']);
```

## 重载服务

修改代码后，常驻内存模式需要重载才能生效：

```bash
php bin/larmias reload
```

现在访问 `http://localhost:9501/`，即可看到 `Hello, Larmias!` 的输出。

## 下一步

- [配置路由](../net/http/routing.md)
- [请求与响应](../net/http/request.md)
- [数据库](../components/database.md)
- [核心架构 · 运行容器](../core/engine.md)
