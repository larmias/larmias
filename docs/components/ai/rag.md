# RAG

检索增强用的是 neuron 的 `RAG`——它和 `Agent` 是**平行继承**关系（都继承 neuron 的 Agent 基类，RAG 把检索节点插在推理之前）。框架提供单独的基类 `RagAgent`，装配逻辑与 `Agent` 共用，由 `AgentManager` 注入向量库与嵌入提供者。

## 定义一个 RAG Agent

```php
namespace App\Ai;

use Larmias\Ai\Agent\RAG\RagAgent;

class DocsAgent extends RagAgent
{
    protected function instructions(): string
    {
        return '只根据检索到的资料回答，资料里没有就直说没有。';
    }
}
```

在 `config/ai.php` 中通过 `store` 与 `embeddings` 引用配置：

```php
'agents' => [
    'docs' => [
        'class' => \App\Ai\DocsAgent::class,
        'provider' => 'deepseek',
        'memory' => 'cache',
        'store' => 'local',          // 引用 ai.rag.stores
        'embeddings' => 'bailian',   // 引用 ai.rag.embeddings.providers
    ],
],
```

调用方式与 Agent 一致：

```php
use Larmias\Ai\Facade\Ai;

$message = Ai::agent('docs', 'user:42')->chat('Larmias 支持哪些引擎？')->getMessage();
```

## 嵌入提供者

```php
'rag' => [
    'embeddings' => [
        'default' => 'bailian',

        'providers' => [
            'bailian' => [
                'driver' => 'openai-like',
                'base_uri' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
                'key' => env('AI_EMBEDDINGS_KEY'),
                'model' => 'text-embedding-v4',
                'dimensions' => 1024,
                'batch' => 10,     // 百炼单请求最多 10 段，必须限制
            ],

            'openai' => [
                'driver' => 'openai',
                'key' => env('OPENAI_API_KEY'),
                'model' => 'text-embedding-3-small',
                'dimensions' => 1536,
            ],

            'ollama' => [
                'driver' => 'ollama',
                'url' => 'http://localhost:11434/api',
                'model' => 'bge-m3',
                'parameters' => [],
            ],
        ],
    ],
],
```

`driver` 支持：

| 取值 | 说明 |
| --- | --- |
| `openai` | neuron 的 `OpenAIEmbeddingsProvider` |
| `openai-like` | 兼容 OpenAI 接口的服务，如阿里百炼；需要 `base_uri` |
| `ollama` | 本地 Ollama，使用 `url` + `model` |
| 类名 | 实现 `EmbeddingsProviderInterface` 的类，由容器解析 |

`batch` 会包一层 `BatchedEmbeddings`，把 neuron 固定 100 条的批量压到服务允许的范围；`dimensions` 用于指定向量维度。

嵌入请求同样走 [HTTP 客户端](/components/ai#http-客户端) 工厂，因此引擎内不会阻塞 worker。

## 向量库

```php
'rag' => [
    'stores' => [
        'default' => 'local',

        'local' => [
            'driver' => 'file',
            'directory' => null,   // 为空时落在运行时目录 ai/rag/{name}
            'name' => 'docs',
            'top_k' => 6,
            'ext' => '.store',
        ],

        'memory' => [
            'driver' => 'memory',
            'top_k' => 4,
        ],

        // 自定义库：driver 写类名，额外构造参数放 arguments
        'qdrant' => [
            'driver' => \App\Ai\QdrantVectorStore::class,
            'arguments' => ['url' => 'http://127.0.0.1:6333'],
            'top_k' => 8,
        ],
    ],
],
```

| `driver` | 说明 |
| --- | --- |
| `memory` | 进程内向量库，重启即丢 |
| `file` | 文件向量库，目录未配置时使用运行时目录下的 `ai/rag/{name}` |
| 类名 | 实现 `VectorStoreInterface` 的类，通过 `arguments` 传构造参数 |

`top_k` 控制召回条数，默认 4；`schema` 可传入自定义文档 schema，默认使用 `RagDocumentSchema`。写入了标准元数据（`source_type`、`source_id`、`source_hash`、`chunk_index`、`title`），自定义字段需自行声明 schema。

## 索引 Markdown

```php
use Larmias\Ai\Agent\RAG\MarkdownSplitter;
use Larmias\Ai\Agent\RAG\RagIndexer;

$indexer = new RagIndexer(
    store: $stores->make('local'),          // 与 Agent 用同一个库
    embeddings: $embeddings->make('bailian'),
    splitter: new MarkdownSplitter(600, 100),
    cache: $cache,                          // 传入缓存后哈希清单可跨进程复用
    manifestPrefix: 'ai:rag:manifest:',
);

$stats = $indexer->indexDirectory(__DIR__ . '/docs');
// ['files' => 12, 'indexed' => 12, 'skipped' => 0, 'chunks' => 48, 'removed' => 0]
```

每个文件按 `source_id` 记录内容哈希：未改动则跳过，改动则先删旧块再写入，因此重复执行不会产生重复召回；已删除或清空为空的来源也会清理旧分片并计入 `removed`，文件暂时读取失败时会保留旧分块并在下次重试。切块先按标题分节（跳过围栏代码块和缩进代码块里的 `#` 行，保留行首缩进），再对超长小节按标点切断并保留重叠，每块带上所属标题；递归收集时跳过符号链接。

## 边界

- `file` 向量库每次检索都会**全量读文件并逐条算余弦**，适合万级以内；再往上换 Qdrant / Elasticsearch 等自定义库。
- 只有余弦相似度，没有 rerank 与关键词混合检索；`PostProcessorInterface` 可挂自定义重排。
- **换嵌入模型必须全量重建索引**：维度不兼容，旧向量无法复用。
- 未配置嵌入或向量库时，`AgentManager` 装配 RAG Agent 会失败；运行时缺少也会抛 `AiException`。
