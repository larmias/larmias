<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Concerns;

use Larmias\Engine\Constants;
use Larmias\Engine\Swoole\Server;
use Swoole\Coroutine\Http\Server as HttpServer;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Larmias\Engine\Swoole\Http\Request;
use Larmias\Engine\Swoole\Http\Response;

/**
 * @mixin Server
 */
trait HasHttpServer
{
    /**
     * @var HttpServer
     */
    protected HttpServer $httpServer;

    /**
     * @return void
     */
    public function initHttpServer(): void
    {
        // 多 worker 同端口监听依赖 SO_REUSEPORT，单 worker 无需开启
        $reusePort = (bool) $this->getSettings(Constants::OPTION_REUSE_PORT, $this->getWorkerNum() > 1);
        $this->httpServer = new HttpServer($this->getWorkerConfig()->getHost(), $this->getWorkerConfig()->getPort(),
            (bool)$this->getSettings(Constants::OPTION_SSL, false),
            $reusePort
        );

        $this->httpServer->set($this->getServerSettings());
    }

    /**
     * @param SwooleRequest $req
     * @param SwooleResponse $resp
     * @return array
     */
    public function makeRequestAndResponse(SwooleRequest $req, SwooleResponse $resp): array
    {
        return [new Request($req, (bool)$this->getSettings(Constants::OPTION_SSL, false)), new Response($resp)];
    }

    /**
     * @return HttpServer
     */
    public function getHttpServer(): HttpServer
    {
        return $this->httpServer;
    }
}