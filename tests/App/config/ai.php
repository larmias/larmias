<?php

declare(strict_types=1);

use function Larmias\Support\env;

return [
    'default' => 'openai',

    'providers' => [
        'openai' => [
            'driver' => 'openai',
            'key' => 'sk-test',
            'model' => 'gpt-4o-mini',
        ],
        'ollama' => [
            'driver' => 'ollama',
            'url' => 'http://127.0.0.1:11434/api',
            'model' => 'qwen2.5',
        ],
    ],

    'http' => [
        // HTTP 客户端：auto 根据运行环境自动选择，可选 auto|larmias|guzzle|curl
        'client' => env('AI_HTTP_CLIENT', 'auto'),
        'timeout' => 30,
        'connect_timeout' => 5,
    ],

    'agents' => [
        'sample' => [
            'class' => \LarmiasTest\Ai\Fixtures\SampleAgent::class,
            'provider' => 'ollama',
            'memory' => 'cache',
        ],
    ],

    'rag' => [
        'embeddings' => [
            'default' => 'fake',
            'providers' => [
                'fake' => ['driver' => \LarmiasTest\Ai\Fixtures\RAG\FakeEmbeddings::class],
                'ollama' => ['driver' => 'ollama', 'model' => 'bge-m3'],
            ],
        ],
        'stores' => [
            'default' => 'memory',
            'memory' => ['driver' => 'memory', 'top_k' => 4],
        ],
    ],

    'skills' => [
        // 'report' => [
        //     'toolkit' => \App\Ai\Skills\ReportToolkit::class,
        //     'agents' => ['assistant'],
        // ],
    ],

    'memory' => [
        'default' => 'cache',
        'stores' => [
            'memory' => [
                'driver' => \NeuronAI\Chat\History\InMemoryMessageStore::class,
            ],
            'cache' => [
                'driver' => \Larmias\Ai\Agent\Memory\CacheMessageStore::class,
                'prefix' => 'ai:chat:',
                'ttl' => 3600,
            ],
            'database' => [
                'driver' => \Larmias\Ai\Agent\Memory\DatabaseMessageStore::class,
                'connection' => null,
                'table' => 'ai_chat_messages',
            ],
        ],
    ],

    'workflow' => [
        'persistence' => 'cache',

        'definitions' => [
            'report' => [
                'class' => \LarmiasTest\Ai\Fixtures\Workflow\AgentWorkflow::class,
                'persistence' => 'memory',
            ],
        ],

        'stores' => [
            'memory' => [
                'driver' => \NeuronAI\Workflow\Persistence\InMemoryPersistence::class,
            ],
            'cache' => [
                'driver' => \Larmias\Ai\Agent\Persistence\CachePersistence::class,
                'prefix' => 'ai:flow:',
                'ttl' => 3600,
            ],
        ],
    ],
];
