# Larmias 框架文档

这是 Larmias 框架的官方文档，使用 VitePress 构建。

## 环境要求

- Node.js >= 18
- npm >= 9

具体版本以 `docs/package.json` 中的 VitePress 版本要求为准。

## 安装依赖

```bash
cd docs
npm ci
```

## 运行开发服务器

```bash
npm run dev
```

启动后，可以通过以下地址访问文档：

```
http://localhost:5173
```

## 构建生产版本

```bash
npm run build
```

构建后的文件将位于 `.vitepress/dist` 目录下。

## 预览生产版本

```bash
npm run preview
```

## 目录结构

```
docs/
├── .vitepress/          # VitePress 配置与主题
│   └── config.js        # 站点与侧边栏配置
├── guide/               # 快速入门（安装、快速开始）
├── core/                # 核心架构（运行容器、依赖注入、服务提供者等）
├── net/                 # 网络服务（HTTP、TCP、WebSocket、客户端）
├── components/          # 组件文档（含 AI 能力、数据库、缓存等）
├── index.md             # 首页
├── package.json         # npm 配置
└── package-lock.json    # npm 依赖锁文件
```

## 贡献文档

如果您想为 Larmias 框架的文档做出贡献，请按照以下步骤：

1. Fork 仓库
2. 创建一个新的分支
3. 编写文档
4. 提交更改
5. 创建 Pull Request