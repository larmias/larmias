<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Ai\Http\HttpClient;
use Larmias\Client\HttpClient as Client;
use NeuronAI\HttpClient\HttpRequest;

/**
 * 用替身传输层替换真实连接的 HTTP 客户端。
 */
class StubHttpClient extends HttpClient
{
    public function __construct(protected RecordingHttpClient $transport)
    {
        parent::__construct(new FakeChannelFactory());
    }

    protected function createClient(HttpRequest $request): Client
    {
        return $this->transport;
    }
}
