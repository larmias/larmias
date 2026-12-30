<?php

declare(strict_types=1);

namespace Larmias\Trace\Output;

use GuzzleHttp\Exception\GuzzleException;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Guzzle\ClientFactory;
use Larmias\Trace\Contracts\OutputInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

class WebSocketLog implements OutputInterface
{
    /**
     * @var array
     */
    protected array $config = [
        'url' => 'http://localhost:8080',
        'debug_id' => '',
        'ignore_error' => false,
        'connect_timeout' => 1,
        'timeout' => 3,
        'ssl_verify' => false,
    ];

    protected ?CoroutineInterface $coroutine = null;

    /**
     * @throws Throwable
     */
    public function __construct(
        protected ClientFactory      $clientFactory,
        protected ContainerInterface $container,
        protected ContextInterface   $context,
        array                        $config = []
    )
    {
        $this->config = array_merge($this->config, $config);
        if ($this->container->has(CoroutineInterface::class)) {
            $coroutine = $this->container->get(CoroutineInterface::class);
            if ($coroutine instanceof CoroutineInterface && $coroutine->isCoroutine()) {
                $this->coroutine = $coroutine;
            }
        }
    }

    public function output(array $data): void
    {
        $messages = [
            'type' => 'group',
            'message' => [
                ['type' => 'text', 'message' => $data['title'] ?? date('Y-m-d H:i:s')]
            ],
        ];

        foreach ($data['tabs'] as $type => $logs) {
            $message = [
                'type' => 'group',
                'title' => $type . '[' . count($logs) . ']',
                'message' => [],
            ];

            foreach ($logs as $msg) {
                if (!is_string($msg)) {
                    $msg = var_export($msg, true);
                }
                $message['message'][] = [
                    'type' => 'text',
                    'message' => $msg,
                ];
            }

            $messages['message'][] = $message;
        }

        $debugId = $this->getDebugId();

        $call = function () use ($messages, $debugId) {
            try {
                $this->send('/logs', [
                    'type' => 'log',
                    'msgType' => 'json',
                    'level' => 'info',
                    'message' => json_encode($messages, JSON_UNESCAPED_UNICODE),
                    'debugId' => $debugId,
                ]);
            } catch (Throwable $e) {
                if (!$this->config['ignore_error']) {
                    throw $e;
                }
            }
        };

        if ($this->coroutine) {
            $this->coroutine->create($call);
        } else {
            $call();
        }
    }

    public function getDebugId(): string
    {
        $debugId = '';
        if ($this->context->has(ServerRequestInterface::class)) {
            /** @var ServerRequestInterface $request */
            $request = $this->context->get(ServerRequestInterface::class);
            $debugId = $request?->getHeaderLine('x-debug-id');
        }

        if (!$debugId) {
            $debugId = $this->config['debug_id'];
        }
        return (string)$debugId;
    }

    /**
     * @param string $path
     * @param mixed $data
     * @return string
     * @throws GuzzleException
     */
    protected function send(string $path = '/', mixed $data = []): string
    {
        $client = $this->clientFactory->create([
            'base_uri' => $this->config['url'],
            'connect_timeout' => $this->config['connect_timeout'] ?? 1,
            'timeout' => $this->config['timeout'] ?? 3,
            'verify' => $this->config['ssl_verify'] ?? false,
        ]);

        return $client->post($path, ['json' => $data])->getBody()->getContents();
    }
}