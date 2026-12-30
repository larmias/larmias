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

class SocketLog implements OutputInterface
{
    /**
     * @var array
     */
    protected array $config = [
        'url' => 'http://localhost:1116',
        'force_client_ids' => [],
        'allow_client_ids' => [],
    ];

    protected ?CoroutineInterface $coroutine = null;

    /**
     * @var string[]
     */
    protected array $css = [
        'sql' => 'color:#009bb4;',
        'sql_warn' => 'color:#009bb4;font-size:14px;',
        'error' => 'color:#f4006b;font-size:14px;',
        'page' => 'color:#40e2ff;background:#171717;',
        'big' => 'font-size:20px;color:red;',
    ];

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

    /**
     * @param array $data
     * @return void
     * @throws GuzzleException
     */
    public function output(array $data): void
    {
        $allowForceClientIds = $this->check();
        if ($allowForceClientIds === null) {
            return;
        }

        $trace[] = [
            'type' => 'group',
            'msg' => $data['title'] ?? date('Y-m-d H:i:s'),
            'css' => $this->css['page'],
        ];

        foreach ($data['tabs'] as $type => $logs) {
            $trace[] = [
                'type' => 'groupCollapsed',
                'msg' => '[ ' . $type . ' ]',
                'css' => '',
            ];

            foreach ($logs as $msg) {
                if (!is_string($msg)) {
                    $msg = var_export($msg, true);
                }
                $trace[] = [
                    'type' => 'log',
                    'msg' => $msg,
                    'css' => '',
                ];
            }

            $trace[] = [
                'type' => 'groupEnd',
                'msg' => '',
                'css' => '',
            ];
        }

        $trace[] = [
            'type' => 'groupEnd',
            'msg' => '',
            'css' => '',
        ];

        $tabId = $this->getClientArg('tabid');
        $clientId = $this->getClientArg('client_id');

        if (!empty($allowForceClientIds)) {
            foreach ($allowForceClientIds as $forceClientId) {
                $clientId = $forceClientId;
                $this->sendToClient($tabId, $clientId, $trace, $forceClientId);
            }
        } else {
            $this->sendToClient($tabId, $clientId, $trace, '');
        }
    }

    /**
     * @param string $tabId
     * @param string $clientId
     * @param array $trace
     * @param string $forceClientId
     * @return void
     * @throws GuzzleException
     */
    protected function sendToClient(string $tabId, string $clientId, array $trace, string $forceClientId): void
    {
        $call = function () use ($tabId, $clientId, $trace, $forceClientId) {
            try {
                $this->send('/' . $clientId, [
                    'tabid' => $tabId,
                    'client_id' => $clientId,
                    'logs' => $trace,
                    'force_client_id' => $forceClientId,
                ]);
            } catch (Throwable) {
            }
        };

        if ($this->coroutine) {
            $this->coroutine->create($call);
        } else {
            $call();
        }
    }

    protected function check(): ?array
    {
        $tabId = $this->getClientArg('tabid');
        if (!$tabId && !$this->config['force_client_ids']) {
            return null;
        }

        $allowClientIds = $this->config['allow_client_ids'];
        if (empty($allowClientIds)) {
            return $this->config['force_client_ids'];
        }

        $allowForceClientIds = array_intersect($allowClientIds, $this->config['force_client_ids']);
        if (!$tabId && !empty($allowForceClientIds)) {
            return $allowForceClientIds;
        }

        $clientId = $this->getClientArg('client_id');
        if (!in_array($clientId, $allowClientIds)) {
            return null;
        }

        return $allowForceClientIds;
    }

    /**
     * @param string $name
     * @return string
     */
    protected function getClientArg(string $name): string
    {
        /** @var ServerRequestInterface $request */
        $request = $this->context->get(ServerRequestInterface::class);
        if (!$request) {
            return '';
        }

        $paramStr = $request->getHeaderLine('SocketLog') ?: $request->getHeaderLine('User-Agent');
        if (!$paramStr) {
            return '';
        }

        if (!preg_match('/SocketLog\((.*?)\)/', $paramStr, $match)) {
            return '';
        }

        parse_str($match[1], $params);

        return $params[$name] ?? '';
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
            'verify' => $this->config['verify'] ?? false,
        ]);

        return $client->post($path, ['json' => $data])->getBody()->getContents();
    }
}