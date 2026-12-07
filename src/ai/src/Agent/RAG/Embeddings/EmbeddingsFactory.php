<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG\Embeddings;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use NeuronAI\RAG\Embeddings\OllamaEmbeddingsProvider;
use NeuronAI\RAG\Embeddings\OpenAIEmbeddingsProvider;
use NeuronAI\RAG\Embeddings\OpenAILikeEmbeddings;

use function class_exists;
use function sprintf;

/**
 * 按配置构建嵌入提供者。
 *
 * driver 支持 openai / openai-like / ollama，也可以直接写实现 EmbeddingsProviderInterface 的类名。
 * batch 用于压缩单次请求条数，适配百炼这类有 10 条上限的服务。
 */
class EmbeddingsFactory
{
    public function __construct(
        protected ContainerInterface $container,
        protected ConfigInterface $config,
        protected ?HttpClientFactory $http = null,
    ) {
    }

    /**
     * @throws AiException
     */
    public function make(?string $name = null): EmbeddingsProviderInterface
    {
        $name ??= (string) $this->config->get('ai.rag.embeddings.default', '');
        $settings = (array) $this->config->get('ai.rag.embeddings.providers.' . $name, []);

        if ($name === '' || $settings === []) {
            throw new AiException(sprintf('AI embeddings provider [%s] is not configured.', $name));
        }

        $provider = $this->build((string) ($settings['driver'] ?? 'openai-like'), $settings, $name);
        $batch = (int) ($settings['batch'] ?? 0);

        return $batch > 0 ? new BatchedEmbeddings($provider, $batch) : $provider;
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function build(string $driver, array $settings, string $name): EmbeddingsProviderInterface
    {
        $dimensions = isset($settings['dimensions']) ? (int) $settings['dimensions'] : null;

        return match ($driver) {
            'openai' => new OpenAIEmbeddingsProvider(
                (string) ($settings['key'] ?? ''),
                (string) ($settings['model'] ?? 'text-embedding-3-small'),
                $dimensions,
                $this->httpClient()
            ),
            'openai-like' => new OpenAILikeEmbeddings(
                (string) ($settings['base_uri'] ?? ''),
                (string) ($settings['key'] ?? ''),
                (string) ($settings['model'] ?? ''),
                $dimensions,
                $this->httpClient()
            ),
            'ollama' => new OllamaEmbeddingsProvider(
                (string) ($settings['model'] ?? 'bge-m3'),
                (string) ($settings['url'] ?? 'http://localhost:11434/api'),
                (array) ($settings['parameters'] ?? []),
                $this->httpClient()
            ),
            default => $this->custom($driver, $name),
        };
    }

    protected function custom(string $class, string $name): EmbeddingsProviderInterface
    {
        if (! class_exists($class)) {
            throw new AiException(sprintf('AI embeddings provider [%s] uses unknown driver [%s].', $name, $class));
        }

        $provider = $this->container->make($class, [], true);

        if (! $provider instanceof EmbeddingsProviderInterface) {
            throw new AiException(sprintf(
                'AI embeddings provider [%s] must implement %s.',
                $name,
                EmbeddingsProviderInterface::class
            ));
        }

        return $provider;
    }

    protected function httpClient(): ?HttpClientInterface
    {
        return $this->http?->make();
    }
}
