---
layout: home

hero:
  name: Larmias
  text: 一个常驻内存的 PHP 开发框架
  tagline: 高性能 · 易扩展 · 优雅设计
  actions:
    - theme: brand
      text: 快速开始
      link: /guide/getting-started
    - theme: alt
      text: 查看文档
      link: /guide/installation
    - theme: alt
      text: GitHub
      link: https://github.com/larmias/larmias

features:
  - title: 常驻内存运行
    details: 基于 Swoole、WorkerMan 等引擎实现常驻内存运行，支持多进程与协程两种运行模式。
  - title: 完整的 PSR 标准
    details: 遵循 PSR-14 事件、PSR-7 HTTP 消息等标准接口，易于集成与扩展。
  - title: 丰富的组件生态
    details: 提供数据库、缓存、队列、认证、AI 能力（Agent / RAG / Workflow）等组件。
  - title: 灵活的网络服务
    details: 内置 HTTP、TCP、UDP、WebSocket 服务与 TCP / HTTP / WebSocket 客户端。
  - title: 注解驱动
    details: 基于 PHP 8 原生 Attribute 实现依赖注入、AOP、路由与事件监听。
  - title: 服务发现
    details: 通过注解与 Composer 元信息自动发现服务提供者、命令、进程与监听器。
---
