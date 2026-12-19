<?php

declare(strict_types=1);
use Larmias\Ai\Agent\Memory\CacheMessageStore;
use Larmias\Ai\Agent\Memory\DatabaseMessageStore;
use Larmias\Ai\Agent\Persistence\CachePersistence;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Providers\Deepseek\Deepseek;
use NeuronAI\Providers\Ollama\Ollama;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Workflow\Persistence\FilePersistence;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;

use function Larmias\Support\env;

return [
    // 默认使用的提供者，对应 providers 中的键名
    'default' => env('AI_PROVIDER', 'deepseek'),

    'providers' => [
        'deepseek' => [
            'driver' => Deepseek::class,
            'key' => env('DEEPSEEK_API_KEY', ''),
            'model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
            'parameters' => [],
        ],

        'openai' => [
            'driver' => OpenAI::class,
            'key' => env('OPENAI_API_KEY', ''),
            'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
            'parameters' => [],
        ],

        'ollama' => [
            'driver' => Ollama::class,
            'url' => env('OLLAMA_URL', 'http://127.0.0.1:11434/api'),
            'model' => env('OLLAMA_MODEL', 'qwen2.5'),
            'parameters' => [],
        ],
    ],

    // HTTP 客户端：auto 依据运行引擎自动选择，可选 auto|larmias|guzzle|curl
    'http' => [
        'client' => env('AI_HTTP_CLIENT', 'auto'),
        'timeout' => (float) env('AI_HTTP_TIMEOUT', '120'),
        'connect_timeout' => (float) env('AI_HTTP_CONNECT_TIMEOUT', '10'),
        // 所有请求都会带上的头，请求自身的头按名称覆盖（不区分大小写）
        'headers' => [],
        // 非流式请求重试：times 为 0 时不重试；流式响应无法安全重放，不参与重试
        'retry' => [
            'times' => (int) env('AI_HTTP_RETRY_TIMES', '0'),
            'delay' => (float) env('AI_HTTP_RETRY_DELAY', '0.5'),
            'max_delay' => (float) env('AI_HTTP_RETRY_MAX_DELAY', '8'),
            'statuses' => [429, 500, 502, 503, 504],
            // 只重试这些方法；POST 重复执行会让副作用重演，需要时显式放行
            'methods' => ['GET', 'PUT', 'DELETE'],
            // 单次请求的总等待预算（秒），0 表示不限制；上游返回 Retry-After 时按它等待
            'budget' => (float) env('AI_HTTP_RETRY_BUDGET', '0'),
        ],
    ],

    // 运行日志：容器存在 Psr\Log\LoggerInterface 时生效
    'logging' => [
        'enabled' => (bool) env('AI_LOGGING', 'true'),
        'level' => env('AI_LOG_LEVEL', 'debug'),   // neuron 事件与运行结束摘要
    ],

    // 工具结果截断：0 表示不限制，超长结果会截断并标注
    'tools' => [
        'result_max_chars' => (int) env('AI_TOOL_RESULT_MAX_CHARS', '0'),
    ],

    // 对外机器人：目前支持企业微信智能机器人（WebSocket 长连接）
    // 同一机器人只能保持一条有效连接，多副本部署请使用主备切换而非同时多连接
    'bot' => [
        'default' => env('AI_BOT', ''),
        'download' => [
            'max_bytes' => (int) env('AI_BOT_DOWNLOAD_MAX_BYTES', 20 * 1024 * 1024), // 0 表示不限制
            'allowed_hosts' => [], // 允许下载的主机白名单，空表示不限制；支持精确主机与 *.example.com
        ],

        'bots' => [
            // 'wecom' => [
            //     'driver' => 'wecom',
            //     'bot_id' => env('WECOM_BOT_ID', ''),
            //     'secret' => env('WECOM_BOT_SECRET', ''),
            //     'ws_url' => env('WECOM_BOT_WS_URL', 'wss://openws.work.weixin.qq.com'),
            //     'heartbeat_interval' => 30000,   // 毫秒，官方建议 30 秒
            //     'heartbeat_miss_limit' => 2,     // 连续未收到回执多少次判定断线
            //     'reconnect_interval' => 1000,    // 毫秒，指数退避基数
            //     'reconnect_max_delay' => 30000,
            //     'max_reconnect_attempts' => 10,  // -1 表示无限重连
            //     'request_timeout' => 10,         // 秒，认证与命令回执等待时间
            //     'ack_timeout' => 5,              // 秒，超时取消该请求的排队回复并触发 error
            //     'max_expired_replies' => 1024,   // 单连接最多保留的超时请求 ID 数
            //     'max_reply_queue' => 500,        // 同一 req_id 的回复队列上限
            //     'transport' => [],               // 透传给 WebSocket 客户端，如 ssl 上下文
            // ],
        ],
    ],

    // Agent 别名 => 类与装配参数，也可以直接把类名传给 Ai::agent()
    'agents' => [
        // 'support' => [
        //     'class' => \App\Ai\SupportAgent::class,
        //     'provider' => 'deepseek',       // 默认取 ai.default
        //     'memory' => 'cache',            // 默认取 ai.memory.default
        //     'thread' => 'user_id',          // 从 Context 中取线程标识的字段名
        //     'context_window' => 32000,
        //     'tool_max_runs' => 10,
        //     'max_steps' => 20,              // 单次运行最大节点步数，防止循环失控
        //     'lease_timeout' => 600,         // 运行租约秒数，进程被杀后多久允许恢复
        //     'output_class' => \App\Ai\Dtos\Answer::class,   // 结构化输出的默认 DTO
        //     'instructions_cache' => true,   // 系统提示词启用提供者缓存（OpenAI/Anthropic 等）
        //     'middleware' => [],             // 全局中间件类名列表
        //     'summarize' => [                // 长会话自动摘要
        //         'max_tokens' => 50000,
        //         'messages_to_keep' => 5,
        //     ],
        //     'tool_search' => [              // 工具按需加载，pool 里的工具不要再写进 tools()
        //         'top_n' => 5,
        //         'pool' => [\App\Ai\Tools\ReportTool::class],
        //     ],
        //     'mcp' => ['remote'],            // 也支持 ['remote' => ['only' => ['search'], 'prefix' => 'support_']]
        // ],
    ],

    // 检索增强：嵌入提供者与向量库，Agent 配置里用 store / embeddings 引用
    'rag' => [
        'embeddings' => [
            'default' => env('AI_EMBEDDINGS', 'bailian'),

            'providers' => [
                // 阿里百炼 text-embedding-v4：单请求最多 10 段，必须限制 batch
                'bailian' => [
                    'driver' => 'openai-like',
                    'base_uri' => env('AI_EMBEDDINGS_BASE_URI', 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
                    'key' => env('AI_EMBEDDINGS_KEY', ''),
                    'model' => env('AI_EMBEDDINGS_MODEL', 'text-embedding-v4'),
                    'dimensions' => (int) env('AI_EMBEDDINGS_DIMENSIONS', '1024'),
                    'batch' => 10,
                ],

                'ollama' => [
                    'driver' => 'ollama',
                    'url' => env('AI_OLLAMA_URL', 'http://localhost:11434/api'),
                    'model' => env('AI_OLLAMA_EMBEDDINGS', 'bge-m3'),
                    'batch' => 8,
                ],
            ],
        ],

        'stores' => [
            'default' => env('AI_RAG_STORE', 'local'),

            'local' => [
                'driver' => 'file',
                'directory' => null,  // 为空时落在运行时目录 ai/rag/{name}
                'name' => 'docs',
                'top_k' => 6,
            ],

            'memory' => [
                'driver' => 'memory',
                'top_k' => 4,
            ],
        ],
    ],

    // 技能：一组工具加一段指南，声明后自动挂到对应 Agent
    'skills' => [
        // 'report' => [
        //     'toolkit' => \App\Ai\Skills\ReportToolkit::class,
        //     'agents' => ['report', 'support'],   // 也支持 '*' 表示全部 Agent
        // ],
    ],

    // MCP：把外部 MCP 服务的工具挂到 Agent。
    // 声明支持双向：Agent 配置里写 mcp（列表，或「服务 => 覆盖项」映射），或服务侧写 agents（含 "*" 表示全部）
    'mcp' => [
        'client' => [
            // 单次请求超时，秒；服务配置里的 timeout 优先
            'timeout' => (float) env('AI_MCP_TIMEOUT', '30'),
            // tools/list 缓存秒数，0 表示每次都拉取；服务配置里的 cache_ttl 优先
            'cache_ttl' => (float) env('AI_MCP_CACHE_TTL', '60'),
            // 服务不可用时是否中断对话；服务配置里的 required 优先（只影响 tools/list 阶段）
            'required' => (bool) env('AI_MCP_REQUIRED', 'true'),
            // 未声明注解的远端工具是否默认自动批准；默认 false 保持需要审批
            'auto_approve' => (bool) env('AI_MCP_AUTO_APPROVE', 'false'),
        ],

        // MCP Server 端：把 Larmias 工具以 MCP 协议暴露给外部客户端
        'server' => [
            'server' => env('MCP_HTTP_SERVER', 'http'),  // 挂到哪个 HTTP server
            'path' => env('MCP_PATH', '/mcp'),
            'middleware' => [],
            'scan' => [],              // 额外扫描 #[McpTool] 的目录
            'page_size' => 50,
            'max_body_size' => 1048576,
            'max_response_size' => 4194304,   // 单条响应上限，字节；0 表示不限制
            'auth' => [
                'mode' => env('MCP_AUTH_MODE', 'none'),   // none|token|signature
                'token' => env('MCP_TOKEN', ''),
                'header' => env('MCP_AUTH_HEADER', 'Authorization'),
                // signature：请求头传时间戳与 hex(hmac_sha256(timestamp . "\n" . body, secret))
                // 带上 X-MCP-Nonce 时签名串为 timestamp . "\n" . nonce . "\n" . body，并在窗口内去重防重放
                'signature_secret' => env('MCP_SIGNATURE_SECRET', ''),
                'signature_window' => 300,                // 允许的时间偏差，秒；0 表示不校验
                'signature_header' => 'X-MCP-Signature',
                'timestamp_header' => 'X-MCP-Timestamp',
                'nonce_header' => 'X-MCP-Nonce',          // 可选；请求带 nonce 时启用重放防护
            ],
            'rate_limit' => [
                'enabled' => (bool) env('MCP_RATE_LIMIT_ENABLED', 'false'),
                'max' => 120,          // 每个窗口允许的请求数
                'window' => 60,        // 窗口长度，秒
                'store' => null,       // 为空时使用默认缓存，缓存不可用时退化为进程内计数
                'prefix' => 'mcp:rate:',
                // 可信反向代理 IP 或 CIDR；只有在列表中的 remote_addr 才采用 client_ip_header
                'trusted_proxies' => [],
                'client_ip_header' => 'X-Forwarded-For',
            ],
            'origin' => ['allow' => []],
            'session' => [
                'driver' => env('MCP_SESSION_DRIVER', 'none'), // none|memory|cache
                'store' => null,
                'prefix' => 'mcp:session:',
                'ttl' => 1800,           // 会话绝对存活时间（从创建时间算起，不随活动续期），秒
                'max' => 10000,          // memory 驱动单进程会话数上限
            ],
            'stdio' => [
                'max_line_length' => 1048576,
            ],
            'sse' => [
                'enabled' => (bool) env('MCP_SSE_ENABLED', 'true'),
                'keep_alive' => 15,
                'max_stream_seconds' => 300,
                'max_streams' => 1000,            // 单 worker 的 SSE 流总数上限
                'max_streams_per_session' => 4,   // 单个会话的 SSE 流上限
            ],
            'protocol' => [
                'versions' => ['2025-06-18', '2025-03-26', '2024-11-05'],
            ],
            'client_request_timeout' => 30,   // 服务端向客户端发起 roots/sampling 请求的等待秒数
            'server_info' => ['name' => 'larmias', 'version' => ''],
            // 实现 McpToolHandlerInterface 的工具类
            'tools' => [],
            // 继承 Larmias\Ai\Agent\Tools\Tool 的工具类，会自动适配
            'ai_tools' => [],
            // 实现 McpResourceHandlerInterface 的资源类
            'resources' => [],
            // 实现 McpPromptHandlerInterface 的提示词类
            'prompts' => [],
        ],

        'servers' => [
            // HTTP 服务：走框架协程 HTTP 客户端，引擎内不会阻塞 worker
            // 'remote' => [
            //     'url' => env('AI_MCP_REMOTE_URL', 'https://example.com/mcp'),
            //     'token' => env('AI_MCP_REMOTE_TOKEN', ''),   // 自动拼成 Bearer
            //     'headers' => [],
            //     'prefix' => 'remote_',   // 多服务工具重名时加前缀，非法字符会归一化为下划线
            //     'only' => [],            // 只暴露这些远端工具名
            //     'exclude' => [],         // 排除这些远端工具名
            //     'guidelines' => '',      // 追加到系统提示词的用法说明
            //     'required' => true,      // false 时服务不可用则跳过该服务工具，不中断对话（只影响 tools/list）
            //     'cache_ttl' => 60,       // 覆盖全局 tools/list 缓存秒数，0 表示不缓存
            //     'auto_approve' => false, // true 时未声明注解的远端工具默认不要求审批
            //     'with' => [],            // 远端工具名 => 回调，可就地修改工具或返回替代实例
            //     'add' => [],             // 本地工具类名列表，追加到该服务工具包
            //     'approval' => false,     // true=全部远端工具审批；['tool']=指定工具审批
            //     'agents' => ['*'],       // 服务侧声明挂到哪些 Agent
            // ],

            // stdio 服务：进程管道是阻塞读，只适合 CLI 或独立进程，不要放在常驻 worker 里
            // 'fs' => [
            //     'command' => 'npx',
            //     'args' => ['-y', '@modelcontextprotocol/server-filesystem', '/data'],
            //     'env' => [],
            //     'timeout' => 20,
            //     'allow_blocking' => false, // 协程 worker 中默认拒绝 stdio，确认会阻塞事件循环时才设为 true
            //     'agents' => ['support'],
            // ],
        ],
    ],

    // 会话存储：memory 仅进程内有效，cache 可跨 worker 共享
    'memory' => [
        'default' => env('AI_MEMORY', 'cache'),

        'stores' => [
            'memory' => [
                'driver' => InMemoryMessageStore::class,
            ],

            'cache' => [
                'driver' => CacheMessageStore::class,
                'store' => env('AI_MEMORY_STORE'),  // 为空时使用默认缓存
                'prefix' => 'ai:chat:',
                'ttl' => (int) env('AI_MEMORY_TTL', '604800'), // 会话空闲过期时间（秒）；已归档的消息在写入 ttl 秒后清理
                // 会话列表索引：让界面能列出历史线程，关闭后 Ai::threads() 返回空数组
                'index' => [
                    'enabled' => (bool) env('AI_THREAD_INDEX', 'false'),
                    'prefix' => 'ai:threads:',
                    'max' => 200,          // 最多保留多少个会话
                    'title_length' => 40,  // 标题截断长度
                    'ttl' => (int) env('AI_MEMORY_TTL', '604800'),
                    'max_retries' => 32,   // 单键 CAS 冲突时的最大重试次数
                ],
            ],

            // 需要审计或按线程查询时使用，建表语句见 publish/sql 目录
            // 会话列表直接从消息表聚合，无需额外配置
            'database' => [
                'driver' => DatabaseMessageStore::class,
                'connection' => null,  // 为空时使用默认数据库连接
                'table' => 'ai_chat_messages',
            ],
        ],
    ],

    // 工作流：persistence 是运行状态存储，definitions 是你定义的工作流
    'workflow' => [
        'persistence' => env('AI_WORKFLOW_PERSISTENCE', 'cache'),

        // 节点级重试：只有使用 RetryableNode 的节点才会生效
        'retry' => [
            'attempts' => 3,
            'delay' => 200,   // 两次尝试之间的等待毫秒数，0 表示不等待
        ],

        // 按节点类覆盖重试策略
        'node_retry' => [
            // \App\Ai\ResearchNode::class => ['attempts' => 5, 'delay' => 500],
        ],

        // 定时暂停的进程内自动恢复；进程重启或 CLI 环境仍需外部调度
        'timer' => [
            'auto_resume' => (bool) env('AI_WORKFLOW_AUTO_RESUME', 'true'),
        ],

        // 工作流别名 => 类与装配参数，也可以直接把类名传给 Ai::workflow()
        'definitions' => [
            // 'report' => [
            //     'class' => \App\Ai\ReportWorkflow::class,
            //     'persistence' => 'cache',      // 默认取 ai.workflow.persistence
            //     'run' => 'report_id',          // 从 Context 中取运行标识的字段名
            //     'max_steps' => 20,             // 单次运行最大节点步数，防止循环失控
            //     'lease_timeout' => 600,        // 运行租约秒数，进程被杀后多久允许恢复
            //     'retain_completion' => false,  // 完成后保留结果，直到调用 acknowledge
            //     'tag' => 'report',             // 运行标签，写入运行快照
            //     // 并发分支只允许提交不让出协程的持久化（memory）；cache 等带 I/O 的后端一律顺序执行
            //     'branch_runner' => 'auto',     // auto|engine|coroutine|sequential|async，或 BranchRunner 类名
            //     'middleware' => [],            // 全局中间件类名列表
            //     // 节点级重试：节点需 use RetryableNode
            //     'node_middleware' => [
            //         \App\Ai\ResearchNode::class => [\Larmias\Ai\Workflow\Middleware\RetryMiddleware::class],
            //     ],
            // ],
        ],

        'stores' => [
            'memory' => [
                'driver' => InMemoryPersistence::class,
            ],

            'cache' => [
                'driver' => CachePersistence::class,
                'store' => env('AI_MEMORY_STORE'),
                'prefix' => 'ai:flow:',
                'ttl' => (int) env('AI_WORKFLOW_TTL', '604800'),
            ],

            'file' => [
                'driver' => FilePersistence::class,
                'directory' => null,  // 为空时使用运行时目录下的 ai/flow
                // 文件后端不是 CAS 协议，不支持并行分支同时提交；auto 会降级为顺序执行
            ],
        ],
    ],
];
