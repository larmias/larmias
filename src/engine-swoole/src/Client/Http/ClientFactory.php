<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Client\Http;

use Larmias\Contracts\Client\Http\ClientFactoryInterface;
use Larmias\Contracts\Client\Http\ClientException;
use Larmias\Contracts\Client\Http\ClientInterface;
use function in_array;
use function strtolower;

class ClientFactory implements ClientFactoryInterface
{
    /**
     * @param string $url
     * @return ClientInterface
     */
    public function make(string $url): ClientInterface
    {
        $result = parse_url($url);
        if (!$result || empty($result['host'])) {
            throw new ClientException('url parse error:' . $url);
        }
        $scheme = strtolower($result['scheme'] ?? 'http');
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new ClientException('url scheme not supported:' . $url);
        }
        $ssl = $scheme === 'https';
        $port = (int)($result['port'] ?? ($ssl ? 443 : 80));
        return new Client($result['host'], $port, $ssl);
    }
}