# 快速开始

Larmias 是一个常驻内存的 PHP 开发框架，支持 Swoole、WorkerMan 等多种引擎。

## 安装

```bash
# 创建项目
composer create-project larmias/larmias-app

# 进入项目目录
cd larmias-app
```

## 启动服务

```bash
# 启动
php bin/larmias.php start
```

## 访问应用

启动成功后，可以通过以下地址访问应用：

```
http://localhost:9501
```

## 项目结构

```
larmias-app/
├── app/                 # 应用目录
│   ├── Controllers/    # 控制器
│   ├── Models/         # 模型
│   └── Middleware/     # 中间件
├── config/             # 配置文件
├── public/             # 静态资源
├── routes/             # 路由定义
├── storage/            # 存储目录
├── vendor/             # 依赖库
├── bin/                # 命令行工具
└── composer.json       # 项目配置
```

## 第一个控制器

在 `app/Controllers/` 目录下创建 `HelloController.php`：

```php
<?php

namespace App\Controller;

use Larmias\HttpServer\Controller;
use Larmias\Http\Message\Request;
use Larmias\Http\Message\Response;

class HelloController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->response->text('Hello, Larmias!');
    }
}
```

## 定义路由

在 `routes/web.php` 文件中添加路由：

```php
<?php

use Larmias\Routing\Router;

Router::get('/', 'HelloController@index');
```

## 重启服务

```bash
php bin/larmias.php reload
```

现在可以访问首页，看到 `Hello, Larmias!` 的输出了。