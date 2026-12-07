<?php

declare(strict_types=1);

namespace Larmias\WebTinker\Listener;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Event\Contracts\ListenerInterface;
use Larmias\Framework\Events\BootApplication;
use Larmias\HttpServer\Routing\Router;
use Larmias\WebTinker\Controller\WebTinkerController;
use Larmias\WebTinker\OutputModifiers\OutputModifier;
use Larmias\WebTinker\OutputModifiers\PrefixDateTime;

class RegisterRoutesListener implements ListenerInterface
{
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
    }

    public function listen(): array
    {
        return [
            BootApplication::class,
        ];
    }

    public function process(object $event): void
    {
        $prefix = $this->config->get('web-tinker.path', '/tinker');
        $serverName = $this->config->get('web-tinker.server', 'http');
        $middleware = (array)$this->config->get('web-tinker.middleware', []);
        $outputModifier = $this->config->get('web-tinker.output_modifier', PrefixDateTime::class);
        $this->container->bind(OutputModifier::class, $outputModifier);
        Router::addServer($serverName, function () use ($prefix, $middleware) {
            Router::group($prefix, function () {
                Router::get('/', [WebTinkerController::class, 'index']);
                Router::post('/', [WebTinkerController::class, 'execute']);
                Router::get('/public/{file}', [WebTinkerController::class, 'renderStaticFile']);
            })->middleware($middleware);
        });
    }
}