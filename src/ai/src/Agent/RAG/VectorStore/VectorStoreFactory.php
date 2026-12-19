<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG\VectorStore;

use Larmias\Ai\Agent\RAG\RagDocumentSchema;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use NeuronAI\RAG\VectorStore\FileVectorStore;
use NeuronAI\RAG\VectorStore\MemoryVectorStore;
use NeuronAI\RAG\VectorStore\VectorStoreInterface;

use function class_exists;
use function defined;
use function is_dir;
use function mkdir;
use function rtrim;
use function sprintf;
use function sys_get_temp_dir;

use const DIRECTORY_SEPARATOR;

/**
 * 按配置构建向量库。
 *
 * driver 支持 memory / file，也可以直接写实现 VectorStoreInterface 的类名（额外参数放在 arguments 里）。
 */
class VectorStoreFactory
{
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
    }

    /**
     * @throws AiException
     */
    public function make(?string $name = null): VectorStoreInterface
    {
        $name ??= (string) $this->config->get('ai.rag.stores.default', '');
        $settings = (array) $this->config->get('ai.rag.stores.' . $name, []);

        if ($name === '' || $settings === []) {
            throw new AiException(sprintf('AI vector store [%s] is not configured.', $name));
        }

        $driver = (string) ($settings['driver'] ?? 'file');
        $topK = isset($settings['top_k']) ? (int) $settings['top_k'] : null;
        $schema = $settings['schema'] ?? RagDocumentSchema::make();

        if ($driver === 'memory') {
            return new MemoryVectorStore($topK ?? 4, $schema);
        }

        if ($driver === 'file') {
            $directory = (string) ($settings['directory'] ?? '');
            $directory = $directory !== '' ? $directory : $this->defaultDirectory($name);

            // 并发创建同一目录时 mkdir 会先报 File exists，抑制告警后再用 is_dir() 判断结果
            if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
                throw new AiException(sprintf('Failed to create AI vector store directory [%s].', $directory));
            }

            return new FileVectorStore(
                rtrim($directory, DIRECTORY_SEPARATOR),
                $topK ?? 4,
                (string) ($settings['name'] ?? $name),
                (string) ($settings['ext'] ?? '.store'),
                $schema
            );
        }

        if (! class_exists($driver)) {
            throw new AiException(sprintf('AI vector store [%s] uses unknown driver [%s].', $name, $driver));
        }

        $store = $this->container->make($driver, (array) ($settings['arguments'] ?? []), true);

        if (! $store instanceof VectorStoreInterface) {
            throw new AiException(sprintf('AI vector store [%s] must implement %s.', $name, VectorStoreInterface::class));
        }

        return $store;
    }

    /**
     * 未配置目录时落在运行时目录下，便于随应用一起清理.
     */
    protected function defaultDirectory(string $name): string
    {
        $base = defined('LARMIAS_RUNTIME_PATH') ? LARMIAS_RUNTIME_PATH : sys_get_temp_dir();

        return rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ai' . DIRECTORY_SEPARATOR . 'rag' . DIRECTORY_SEPARATOR . $name;
    }
}
