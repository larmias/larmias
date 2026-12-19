<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Providers;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Annotation\Handler\McpPromptAnnotationHandler;
use Larmias\Ai\Mcp\Server\Annotation\Handler\McpResourceAnnotationHandler;
use Larmias\Ai\Mcp\Server\Annotation\Handler\McpToolAnnotationHandler;
use Larmias\Ai\Mcp\Server\Annotation\McpPrompt;
use Larmias\Ai\Mcp\Server\Annotation\McpResource;
use Larmias\Ai\Mcp\Server\Annotation\McpTool;
use Larmias\Ai\Mcp\Server\Commands\McpServeCommand;
use Larmias\Ai\Mcp\Server\Contracts\McpClientRequesterInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpNotificationBroadcasterInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpPromptRegistryInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpResourceRegistryInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpSessionStoreInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpToolRegistryInterface;
use Larmias\Ai\Mcp\Server\Http\Listener\RegisterRoutesListener;
use Larmias\Ai\Mcp\Server\Http\RateLimit\RateLimiter;
use Larmias\Ai\Mcp\Server\Http\Sse\SseHub;
use Larmias\Ai\Mcp\Server\Http\Sse\SseNotificationBroadcaster;
use Larmias\Ai\Mcp\Server\Protocol\CancellationRegistry;
use Larmias\Ai\Mcp\Server\Protocol\ClientRequester;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Ai\Mcp\Server\Protocol\McpServerObserver;
use Larmias\Ai\Mcp\Server\Protocol\ServerRequestRegistry;
use Larmias\Ai\Mcp\Server\Protocol\SubscriptionRegistry;
use Larmias\Ai\Mcp\Server\Registry\PromptRegistry;
use Larmias\Ai\Mcp\Server\Registry\ResourceRegistry;
use Larmias\Ai\Mcp\Server\Registry\ToolRegistry;
use Larmias\Ai\Mcp\Server\Session\ArraySessionStore;
use Larmias\Ai\Mcp\Server\Session\CacheSessionStore;
use Larmias\Contracts\Annotation\AnnotationInterface;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Di\ClassScannerInterface;
use Larmias\Framework\ServiceProvider;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function is_array;
use function is_string;
use function max;
use function register_shutdown_function;

/**
 * MCP Server 端（D1：HTTP + tools）。
 */
class McpServerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->container->bindIf([
            McpToolRegistryInterface::class => ToolRegistry::class,
            McpResourceRegistryInterface::class => ResourceRegistry::class,
            McpPromptRegistryInterface::class => PromptRegistry::class,
            SseHub::class => SseHub::class,
            CancellationRegistry::class => CancellationRegistry::class,
            SubscriptionRegistry::class => SubscriptionRegistry::class,
            ServerRequestRegistry::class => ServerRequestRegistry::class,
            McpNotificationBroadcasterInterface::class => SseNotificationBroadcaster::class,
        ]);

        if (! $this->container->has(McpSessionStoreInterface::class)) {
            $this->container->bind(
                McpSessionStoreInterface::class,
                static function (ContainerInterface $container): McpSessionStoreInterface {
                    /** @var ConfigInterface $config */
                    $config = $container->get(ConfigInterface::class);
                    $ttl = (int) $config->get('ai.mcp.server.session.ttl', 1800);

                    if ((string) $config->get('ai.mcp.server.session.driver', 'none') !== 'cache') {
                        return new ArraySessionStore(
                            $ttl,
                            max(1, (int) $config->get('ai.mcp.server.session.max', 10000))
                        );
                    }

                    $store = $config->get('ai.mcp.server.session.store');
                    $cache = is_string($store) && $store !== ''
                        ? $container->get($store)
                        : $container->get(CacheInterface::class);

                    if (! $cache instanceof CacheInterface) {
                        throw new AiException('MCP cache session store must implement ' . CacheInterface::class . '.');
                    }

                    return new CacheSessionStore(
                        $cache,
                        (string) $config->get('ai.mcp.server.session.prefix', 'mcp:session:'),
                        $ttl
                    );
                }
            );
        }

        if (! $this->container->has(McpClientRequesterInterface::class)) {
            $this->container->bind(
                McpClientRequesterInterface::class,
                static function (ContainerInterface $container): McpClientRequesterInterface {
                    /** @var ConfigInterface $config */
                    $config = $container->get(ConfigInterface::class);

                    return new ClientRequester(
                        $container->get(ServerRequestRegistry::class),
                        $container->has(McpNotificationBroadcasterInterface::class)
                            ? $container->get(McpNotificationBroadcasterInterface::class)
                            : null,
                        (float) $config->get('ai.mcp.server.client_request_timeout', 30)
                    );
                }
            );
        }

        if (! $this->container->has(McpProtocol::class)) {
            $this->container->bind(McpProtocol::class, static function (ContainerInterface $container): McpProtocol {
                /** @var ConfigInterface $config */
                $config = $container->get(ConfigInterface::class);
                $driver = (string) $config->get('ai.mcp.server.session.driver', 'none');

                $protocol = new McpProtocol(
                    $container->get(McpToolRegistryInterface::class),
                    $container->get(McpResourceRegistryInterface::class),
                    $container->get(McpPromptRegistryInterface::class),
                    $container->get(McpSessionStoreInterface::class),
                    $driver !== '' && $driver !== 'none',
                    (array) $config->get('ai.mcp.server.server_info', ['name' => 'larmias', 'version' => '']),
                    (array) $config->get('ai.mcp.server.protocol.versions', ['2025-06-18']),
                    (int) $config->get('ai.mcp.server.page_size', 50),
                    $container->get(CancellationRegistry::class),
                    new McpServerObserver(
                        $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null,
                        $container->has(EventDispatcherInterface::class)
                            ? $container->get(EventDispatcherInterface::class)
                            : null
                    ),
                    $container->get(SubscriptionRegistry::class),
                    $container->has(McpNotificationBroadcasterInterface::class)
                        ? $container->get(McpNotificationBroadcasterInterface::class)
                        : null,
                    $container->get(ServerRequestRegistry::class),
                );

                $protocol->setMaxPayloadSize((int) $config->get('ai.mcp.server.max_response_size', 4194304));

                return $protocol;
            });
        }

        if (! $this->container->has(RateLimiter::class)) {
            $this->container->bind(RateLimiter::class, static function (ContainerInterface $container): RateLimiter {
                /** @var ConfigInterface $config */
                $config = $container->get(ConfigInterface::class);
                $store = $config->get('ai.mcp.server.rate_limit.store');
                $name = is_string($store) && $store !== '' ? $store : CacheInterface::class;
                $cache = $container->has($name) ? $container->get($name) : null;

                return new RateLimiter(
                    $cache instanceof CacheInterface ? $cache : null,
                    (string) $config->get('ai.mcp.server.rate_limit.prefix', 'mcp:rate:')
                );
            });
        }

        if ($this->container->has(AnnotationInterface::class)) {
            $this->addAnnotationHandler(McpTool::class, McpToolAnnotationHandler::class);
            $this->addAnnotationHandler(McpResource::class, McpResourceAnnotationHandler::class);
            $this->addAnnotationHandler(McpPrompt::class, McpPromptAnnotationHandler::class);
        }
    }

    public function boot(): void
    {
        $scan = $this->config->get('ai.mcp.server.scan', []);

        if (is_array($scan) && $scan !== [] && $this->container->has(ClassScannerInterface::class)) {
            $this->registerClassScanPath($scan);
        }

        $this->listener(RegisterRoutesListener::class);
        $this->commands(McpServeCommand::class);

        /** @var McpToolRegistryInterface $tools */
        $tools = $this->container->get(McpToolRegistryInterface::class);

        foreach (['tools', 'ai_tools'] as $key) {
            foreach ((array) $this->config->get('ai.mcp.server.' . $key, []) as $class) {
                if (is_string($class) && $class !== '') {
                    $tools->registerClass($class);
                }
            }
        }

        /** @var McpResourceRegistryInterface $resources */
        $resources = $this->container->get(McpResourceRegistryInterface::class);

        foreach ((array) $this->config->get('ai.mcp.server.resources', []) as $class) {
            if (is_string($class) && $class !== '') {
                $resources->registerClass($class);
            }
        }

        /** @var McpPromptRegistryInterface $prompts */
        $prompts = $this->container->get(McpPromptRegistryInterface::class);

        foreach ((array) $this->config->get('ai.mcp.server.prompts', []) as $class) {
            if (is_string($class) && $class !== '') {
                $prompts->registerClass($class);
            }
        }

        $this->registerSseShutdown();
    }

    /**
     * 进程退出前结束 SSE 长连接，避免客户端只能等心跳超时后再重连。
     */
    protected function registerSseShutdown(): void
    {
        $hub = $this->container->get(SseHub::class);

        if (! $hub instanceof SseHub) {
            return;
        }

        register_shutdown_function(static function () use ($hub): void {
            try {
                $hub->closeAll();
            } catch (Throwable) {
            }
        });
    }
}
