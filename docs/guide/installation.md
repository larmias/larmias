# 安装

Larmias 框架需要 PHP 8.1 或更高版本，并且需要安装一些必要的扩展。

## 环境要求

- PHP >= 8.1
- Composer
- 必要扩展：
  - mbstring
  - ctype
  - json
  - fileinfo
  - redis
  - curl
  - openssl
  - pdo
  - gd
  - simplexml
  - libxml

## 可选扩展

- swoole >= 4.8.0（如果使用 Swoole 引擎）

## 安装框架

### 使用 Composer 创建项目

最简单的方式是使用 Composer 创建一个新的 Larmias 项目：

```bash
composer create-project larmias/larmias-app
```

### 手动安装

如果你想在现有项目中安装 Larmias，可以使用 Composer 直接安装：

```bash
composer require larmias/larmias
```

## 验证安装

安装完成后，可以通过以下命令查看 Larmias 版本：

```bash
php bin/larmias --version
```

## 配置环境变量

Larmias 使用 `.env` 文件来管理环境变量，你可以复制 `.env.example` 文件来创建自己的 `.env` 文件：

```bash
cp .env.example .env
```

然后根据你的环境修改 `.env` 文件中的配置：

```bash
# 应用配置
APP_NAME=Larmias
APP_ENV=local
APP_DEBUG=true

# 服务器配置
SERVER_HOST=0.0.0.0
SERVER_PORT=9501
SERVER_ENGINE=swoole

# 数据库配置
DB_DRIVER=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=larmias
DB_USERNAME=root
DB_PASSWORD=root

# Redis配置
REDIS_HOST=localhost
REDIS_PORT=6379
REDIS_PASSWORD=
REDIS_DB=0
```

## 下一步

安装完成后，你可以：

- [启动服务](./getting-started.md#启动服务)
- [配置路由](../components/routing.md)
- [使用数据库](../components/database.md)
