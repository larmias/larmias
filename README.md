<p align="center">
  <a href="https://larmias.github.io/larmias/">
    <img src="./build/resource/logo.png" alt="Larmias" width="220" />
  </a>
</p>

<p align="center">
  <a href="https://www.php.net/"><img src="https://img.shields.io/badge/php-%3E%3D8.1-777BB4?logo=php&logoColor=white" alt="PHP 8.1+"></a>
  <a href="https://packagist.org/packages/larmias/larmias"><img src="https://img.shields.io/packagist/v/larmias/larmias.svg?label=packagist" alt="Packagist"></a>
  <a href="https://github.com/larmias/larmias/blob/main/LICENSE"><img src="https://img.shields.io/badge/license-MIT-green.svg" alt="MIT License"></a>
</p>

# Larmias

Larmias 是一个面向常驻内存场景的 PHP 开发框架，基于事件循环与多进程模型运行，支持 Swoole、WorkerMan 等引擎，并提供 HTTP、WebSocket、TCP、UDP 服务端与 TCP、HTTP、WebSocket 客户端能力。

框架通过 `Larmias\Engine` 抽象屏蔽底层引擎差异，遵循 PSR-11 容器、PSR-14 事件、PSR-7 HTTP 消息等接口，以依赖注入和服务提供者组织组件。

- 官网与文档：[https://larmias.github.io/larmias/](https://larmias.github.io/larmias/)
- GitHub：[https://github.com/larmias/larmias](https://github.com/larmias/larmias)

## 核心特性

- **常驻内存**：减少请求间的重复初始化，支持多进程与协程运行模式。
- **多引擎支持**：通过统一引擎抽象切换 Swoole / WorkerMan 驱动，业务代码无需直接依赖具体引擎 API。
- **网络服务与客户端**：内置 HTTP、WebSocket、TCP、UDP Server，以及 HTTP、WebSocket、TCP Client。
- **PSR 与依赖注入**：基于 PSR 接口和 DI 容器组织服务，组件可替换、可复用。
- **注解与服务发现**：使用 PHP 8 Attribute 声明路由、注入与监听，结合 Composer 元信息发现服务提供者、命令、进程与监听器。
- **组件生态**：数据库、缓存、队列、认证、Redis、文件系统、JWT、AI（Agent / RAG / Workflow）等组件。
- **工程化支持**：命令行入口、测试套件、静态分析与代码风格检查。

## 环境要求

- PHP >= 8.1
- Composer
- 必需扩展：`mbstring`、`ctype`、`json`、`fileinfo`、`redis`、`curl`、`openssl`、`pdo`、`gd`、`simplexml`、`libxml`
- 可选扩展：`ext-swoole ^4.8.*`（使用 Swoole 引擎时）

## 快速开始

推荐使用应用骨架创建项目：

```bash
composer create-project larmias/larmias-app
cd larmias-app
php bin/larmias start
```

> 本仓库是框架库本身，不包含 `bin/` 启动入口；启动命令由应用骨架 `larmias-app` 提供。

在已有项目中引入框架：

```bash
composer require larmias/larmias
```

定义路由：

```php
<?php

use Larmias\HttpServer\Routing\Router;

Router::get('/', function () {
    return 'Hello, Larmias!';
});
```

启动后访问 `http://localhost:9501`。端口可在应用配置中调整。

## 常用组件

| 领域 | 组件 | 文档 |
| --- | --- | --- |
| 核心 | 容器、服务提供者、事件、注解、协程 | [核心架构](https://larmias.github.io/larmias/core/engine) |
| HTTP 服务 | 路由、请求、响应、中间件、Session、CSRF | [HTTP 服务](https://larmias.github.io/larmias/net/http/routing) |
| WebSocket 服务 | WebSocket Server、SocketIO | [WebSocket 服务](https://larmias.github.io/larmias/net/websocket/socket-io) |
| 客户端 | HTTP、TCP、WebSocket 客户端及连接池代理 | [客户端](https://larmias.github.io/larmias/net/client/) |
| 数据与存储 | 数据库、缓存、Redis、文件系统、连接池 | [数据库](https://larmias.github.io/larmias/components/database) |
| 安全与认证 | 认证、JWT、验证码、加密 | [认证](https://larmias.github.io/larmias/components/auth) |
| AI | Agent、RAG、Workflow、智能机器人 | [AI 能力](https://larmias.github.io/larmias/components/ai) |

## 仓库结构

```text
src/<module>/    # 组件包，一个目录对应一个 Composer 包
src/contracts/   # 契约层，仅包含接口与契约异常
tests/           # PHPUnit 测试
docs/            # VitePress 文档站
build/           # 发布与构建脚本
```

## 开发与验证

```bash
composer install
composer analyse
composer cs-fix src
php vendor/bin/php-cs-fixer fix --dry-run --diff src
```

测试按 `unit` / `engine` / `integration` 三层组织，分层与运行方式见 [TESTING.md](TESTING.md)：

```bash
composer test              # unit（默认）
composer test:unit         # unit
composer test:engine       # engine，需 Swoole 扩展
composer test:integration  # integration，需 Redis/MySQL 等外部服务
composer test:all          # 三层全跑
```

也可直接用入口脚本，私有参数 `--engine=swoole|workerman|none` 之外的参数透传给 PHPUnit：

```bash
php tests/phpunit --engine=none
php tests/phpunit --engine=swoole --group engine
php tests/phpunit --engine=workerman --group engine
php tests/phpunit --list-engines
```

构建文档站：

```bash
cd docs && npm ci && npm run build
```

## 文档

- [安装](https://larmias.github.io/larmias/guide/installation)
- [快速开始](https://larmias.github.io/larmias/guide/getting-started)
- [核心架构](https://larmias.github.io/larmias/core/engine)
- [HTTP 服务](https://larmias.github.io/larmias/net/http/routing)
- [客户端](https://larmias.github.io/larmias/net/client/)

## 参与贡献

欢迎通过 [GitHub Issues](https://github.com/larmias/larmias/issues) 反馈问题，或提交 Pull Request。如果 Larmias 对你有帮助，也欢迎在 [GitHub](https://github.com/larmias/larmias) 点个 Star。

## 许可证

[MIT](./LICENSE)
