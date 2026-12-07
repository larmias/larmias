<p align="center">
    <br>
    <img src="./build/resource/logo.jpg" alt="Larmias"  />
    <br>
</p>

## 简介

Larmais一个现代化高性能常驻内存的php开发框架，支持多引擎容器如 Workerman、Swoole等引擎容器，支持HTTP Server、WebSocket、TCP Server、UDP Server 以及多进程等功能。遵循PSR设计规范，采用依赖注入设计，确保支持 `可替换` 和 `可复用` 的特性，引擎驱动设计理念使切换容器只需切换对应驱动即可完成底层引擎的切换。

## 请帮忙 Star 一下

- https://github.com/larmias/larmias
- 
## 设计理念

**Larmias（拉米亚斯）**

- 对于简单，简洁的API设计和易于理解的接口，尽最大努力做到`全的轻量化`。
- 对于高效，常驻内存设计，采用事件循环模型，充分利用操作系统的多进程能力，处理并发任务，避免阻塞和等待。