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
    ],

    // 对外机器人：目前支持企业微信智能机器人（WebSocket 长连接）
    // 同一机器人只能保持一条有效连接，多副本部署请使用主备切换而非同时多连接
    'bot' => [
        'default' => env('AI_BOT', ''),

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
    // 声明支持双向：Agent 配置里写 mcp 列表，或服务侧写 agents 列表（含 "*" 表示全部）
    'mcp' => [
        'client' => [
            // 单次请求超时，秒；服务配置里的 timeout 优先
            'timeout' => (float) env('AI_MCP_TIMEOUT', '30'),
            // tools/list 缓存秒数，0 表示每次都拉取；服务配置里的 cache_ttl 优先
            'cache_ttl' => (float) env('AI_MCP_CACHE_TTL', '60'),
            // 服务不可用时是否中断对话；服务配置里的 required 优先
            'required' => (bool) env('AI_MCP_REQUIRED', 'true'),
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
            //     'required' => true,      // false 时服务不可用则跳过该服务工具，不中断对话
            //     'cache_ttl' => 60,       // 覆盖全局 tools/list 缓存秒数，0 表示不缓存
            //     'agents' => ['*'],       // 服务侧声明挂到哪些 Agent
            // ],

            // stdio 服务：进程管道是阻塞读，只适合 CLI 或独立进程，不要放在常驻 worker 里
            // 'fs' => [
            //     'command' => 'npx',
            //     'args' => ['-y', '@modelcontextprotocol/server-filesystem', '/data'],
            //     'env' => [],
            //     'timeout' => 20,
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
                'ttl' => (int) env('AI_MEMORY_TTL', '604800'),
            ],

            // 需要审计或按线程查询时使用，建表语句见 publish/sql 目录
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

        // 工作流别名 => 类与装配参数，也可以直接把类名传给 Ai::workflow()
        'definitions' => [
            // 'report' => [
            //     'class' => \App\Ai\ReportWorkflow::class,
            //     'persistence' => 'cache',   // 默认取 ai.workflow.persistence
            //     'run' => 'report_id',       // 从 Context 中取运行标识的字段名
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
            ],
        ],
    ],
];
