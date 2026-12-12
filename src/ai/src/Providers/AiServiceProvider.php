<?php

declare(strict_types=1);

namespace Larmias\Ai\Providers;

use Larmias\Ai\Agent\AgentManager;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Agent\RAG\Embeddings\EmbeddingsFactory;
use Larmias\Ai\Agent\RAG\VectorStore\VectorStoreFactory;
use Larmias\Ai\Agent\Skills\SkillManager;
use Larmias\Ai\Agent\Tools\ToolResolver;
use Larmias\Ai\AiManager;
use Larmias\Ai\Bot\BotManager;
use Larmias\Ai\Bot\Contracts\BotManagerInterface;
use Larmias\Ai\Bot\Contracts\TransportFactoryInterface;
use Larmias\Ai\Bot\Transport\TransportFactory;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Contracts\ProviderFactoryInterface;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\Mcp\Contracts\McpManagerInterface;
use Larmias\Ai\ProviderFactory;
use Larmias\Ai\Workflow\Contracts\WorkflowAutoResumeInterface;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Ai\Workflow\WorkflowManager;
use Larmias\Ai\Workflow\WorkflowTimer;
use Larmias\Framework\ServiceProvider;
use Throwable;

class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->container->bindIf([
            HttpClientFactory::class => HttpClientFactory::class,
            ProviderFactoryInterface::class => ProviderFactory::class,
            AiManagerInterface::class => AiManager::class,
            AiManager::class => AiManager::class,
            ToolResolver::class => ToolResolver::class,
            StoreFactory::class => StoreFactory::class,
            PersistenceFactory::class => PersistenceFactory::class,
            SkillManager::class => SkillManager::class,
            EmbeddingsFactory::class => EmbeddingsFactory::class,
            VectorStoreFactory::class => VectorStoreFactory::class,
            AgentManagerInterface::class => AgentManager::class,
            AgentManager::class => AgentManager::class,
            WorkflowManagerInterface::class => WorkflowManager::class,
            WorkflowManager::class => WorkflowManager::class,
            WorkflowAutoResumeInterface::class => WorkflowTimer::class,
            WorkflowTimer::class => WorkflowTimer::class,
            TransportFactoryInterface::class => TransportFactory::class,
            BotManagerInterface::class => BotManager::class,
            BotManager::class => BotManager::class,
            McpManagerInterface::class => McpManager::class,
            McpManager::class => McpManager::class,
        ]);
    }

    /**
     * @throws Throwable
     */
    public function boot(): void
    {
        if ($this->app === null) {
            return;
        }

        $this->publishes(static::class, [
            __DIR__ . '/../../publish/ai.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'ai.php',
        ]);
    }
}
