import {defineConfig} from 'vitepress'

export default defineConfig({
    // 本地开发默认根路径；GitHub Actions 构建时注入项目 Pages 的子路径
    base: process.env.DOCS_BASE || '/',
    title: 'Larmias',
    description: 'A memory resident php development framework.',
    lang: 'zh-CN',
    theme: './theme',
    themeConfig: {
        nav: [
            {text: '首页', link: '/'},
            {text: '快速入门', link: '/guide/installation'},
            {text: '核心架构', link: '/core/engine'},
            {text: '网络服务', link: '/net/http/routing'},
            {text: '组件', link: '/components/'},
        ],
        sidebar: {
            '/guide/': [
                {
                    text: '快速入门',
                    items: [
                        {text: '安装', link: '/guide/installation'},
                        {text: '快速开始', link: '/guide/getting-started'},
                    ],
                },
            ],
            '/core/': [
                {
                    text: '核心架构',
                    items: [
                        {text: '运行容器', link: '/core/engine'},
                        {text: '依赖注入', link: '/core/container'},
                        {text: '服务提供者', link: '/core/provider'},
                        {text: '注解', link: '/core/annotation'},
                        {text: '配置', link: '/core/config'},
                        {text: '事件', link: '/core/event'},
                        {text: '协程', link: '/core/coroutine'},
                    ],
                },
            ],
            '/net/': [
                {
                    text: 'HTTP服务',
                    items: [
                        {text: '路由', link: '/net/http/routing'},
                        {text: '请求', link: '/net/http/request'},
                        {text: '响应', link: '/net/http/response'},
                        {text: '中间件', link: '/net/http/middleware'},
                        {text: 'Session会话管理', link: '/net/http/session'},
                        {text: 'CSRF防护', link: '/net/http/csrf'},
                    ],
                },
                {
                    text: 'WebSocket服务',
                    items: [
                        {text: 'SocketIO', link: '/net/websocket/socket-io'},
                    ],
                },
                {
                    text: '共享内存服务',
                    items: [
                        {text: '服务端', link: '/net/tcp/shared-memory'},
                        {text: '客户端', link: '/net/tcp/shared-memory-client'},
                    ],
                },
                {
                    text: '客户端',
                    items: [
                        {text: '概览', link: '/net/client/'},
                        {text: 'TCP 客户端', link: '/net/client/tcp'},
                        {text: 'HTTP 客户端', link: '/net/client/http'},
                        {text: 'Guzzle客户端', link: '/net/http/guzzle'},
                        {text: 'WebSocket 客户端', link: '/net/client/websocket'},
                    ],
                },
            ],
            '/components/': [
                {
                    text: '基础核心',
                    items: [
                        {text: '异常', link: '/components/exception'},
                        {text: '日志', link: '/components/log'},
                        {text: '验证', link: '/components/validator'},
                        {text: '加密', link: '/components/encryption'},
                        {text: '国际化', link: '/components/translation'},
                    ],
                },
                {
                    text: '数据存储',
                    items: [
                        {text: '数据库', link: '/components/database'},
                        {text: '数据库迁移', link: '/components/database-migration'},
                        {text: 'Redis', link: '/components/redis'},
                        {text: '缓存', link: '/components/cache'},
                        {text: '文件系统', link: '/components/file-system'},
                        {text: '连接池', link: '/components/pool'},
                    ],
                },
                {
                    text: '安全与认证',
                    items: [
                        {text: '认证', link: '/components/auth'},
                        {text: 'JWT认证', link: '/components/jwt-auth'},
                        {text: '验证码', link: '/components/captcha'},
                    ],
                },
                {
                    text: '并发与异步',
                    items: [
                        {text: '锁', link: '/components/lock'},
                        {text: '队列', link: '/components/queue'},
                        {text: '任务', link: '/components/task'},
                        {text: '限流', link: '/components/throttle'},
                    ],
                },
                {
                    text: '通用功能',
                    items: [
                        {text: '分页', link: '/components/pagination'},
                        {text: '视图引擎', link: '/components/view'},
                        {text: '定时任务', link: '/components/crontab'},
                        {text: '雪花 ID', link: '/components/snowflake'},
                        {text: '常量', link: '/components/constants'},
                        {text: '集合', link: '/components/collection'},
                        {text: '字符串工具', link: '/components/stringable'},
                        {text: '宏扩展', link: '/components/macroable'},
                        {text: '管道', link: '/components/pipeline'},
                    ],
                },
                {
                    text: 'RPC 与通信',
                    items: [
                        {text: 'JSON-RPC', link: '/components/json-rpc'},
                        {text: '编解码', link: '/components/codec'},
                    ],
                },
                {
                    text: '工具与部署',
                    items: [
                        {text: '命令行', link: '/components/command'},
                        {text: '打包', link: '/components/phar'},
                        {text: '调试', link: '/components/trace'},
                        {text: '文件监听', link: '/components/file-watcher'},
                        {text: 'Tinker', link: '/components/tinker'},
                        {text: 'Web Tinker', link: '/components/web-tinker'},
                        {text: '测试', link: '/components/testing'},
                    ],
                },
                {
                    text: 'AI能力',
                    items: [
                        {text: '概览', link: '/components/ai'},
                        {text: 'Agent', link: '/components/ai/agent'},
                        {text: 'MCP', link: '/components/ai/mcp'},
                        {text: 'RAG', link: '/components/ai/rag'},
                        {text: 'Workflow', link: '/components/ai/workflow'},
                        {text: '智能机器人', link: '/components/bot'},
                    ],
                },
            ],
        },
        socialLinks: [{icon: 'github', link: 'https://github.com/larmias/larmias'}],
        outline: {
            level: [2, 3],
            label: '目录',
        },
        docFooter: {
            prev: '上一页',
            next: '下一页',
        },
        returnToTopLabel: '回到顶部',
        sidebarMenuLabel: '菜单',
        darkModeSwitchLabel: '主题',
        lastUpdated: {
            text: '最后更新于',
            formatOptions: {
                dateStyle: 'full',
                timeStyle: 'medium',
            },
        },
    },
    head: [
        ['link', {rel: 'icon', href: '/favicon.ico'}],
        ['meta', {name: 'theme-color', content: '#3c8772'}],
    ],
    markdown: {
        lineNumbers: true,
    },
})
