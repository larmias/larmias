# Larmias 框架文档

这是 Larmias 框架的官方文档，使用 VitePress 构建。

## 环境要求

- Node.js >= 16.14
- npm >= 8

## 安装依赖

```bash
npm install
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
├── docs/                 # 文档内容
│   ├── .vitepress/      # VitePress 配置
│   ├── guide/           # 指南文档
│   ├── components/      # 组件文档
│   ├── api/             # API 文档
│   └── index.md         # 首页
├── .gitignore           # Git 忽略文件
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