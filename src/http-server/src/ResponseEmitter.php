<?php

declare(strict_types=1);

namespace Larmias\HttpServer;

use Larmias\Contracts\FileInterface;
use Larmias\Contracts\Http\ResponseEmitterInterface;
use Larmias\Contracts\Http\ResponseInterface;
use Larmias\HttpServer\Contracts\SseResponseInterface;
use Larmias\Support\Helper;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use function array_filter;
use function in_array;
use function method_exists;
use function rawurlencode;
use function strtolower;
use const ARRAY_FILTER_USE_KEY;

class ResponseEmitter implements ResponseEmitterInterface
{
    /**
     * response emit.
     * @param PsrResponseInterface $psrResponse
     * @param ResponseInterface $response
     * @param bool $withContent
     * @return void
     */
    public function emit(PsrResponseInterface $psrResponse, ResponseInterface $response, bool $withContent = true): void
    {
        if ($psrResponse instanceof SseResponseInterface) {
            $sseEmitter = $psrResponse->getSseEmitter();
            if ($sseEmitter) {
                // SSE 响应同样需要应用状态码、响应头与 Cookie（如追踪头、CORS），但需剔除会破坏流式输出的长度/传输编码头
                $sseResponse = $this->applyResponseMetadata($psrResponse, $response, true);
                $sseEmitter->emit($sseResponse);
                return;
            }
        }

        $content = $psrResponse->getBody();

        $response = $this->applyResponseMetadata($psrResponse, $response);

        if ($content instanceof FileInterface) {
            if ($withContent) {
                $response->sendFile($content->getFilename());
            } else {
                $response->end();
            }
            return;
        }

        if ($withContent) {
            $response->end((string)$content);
        } else {
            $response->end();
        }
    }

    /**
     * 将 PSR 响应的状态码、响应头与 Cookie 同步到底层响应
     * @param PsrResponseInterface $psrResponse
     * @param ResponseInterface $response
     * @param bool $streaming
     * @return ResponseInterface
     */
    protected function applyResponseMetadata(PsrResponseInterface $psrResponse, ResponseInterface $response, bool $streaming = false): ResponseInterface
    {
        $headers = $psrResponse->getHeaders();
        if ($streaming) {
            $headers = array_filter(
                $headers,
                static fn(string $name): bool => !in_array(strtolower($name), ['content-length', 'transfer-encoding'], true),
                ARRAY_FILTER_USE_KEY
            );
        }

        $response = $response->withHeaders($headers)
            ->status($psrResponse->getStatusCode(), $psrResponse->getReasonPhrase());

        if (method_exists($psrResponse, 'getCookies')) {
            foreach ($psrResponse->getCookies() as $paths) {
                foreach ($paths ?? [] as $items) {
                    foreach ($items ?? [] as $cookie) {
                        if (Helper::isMethodsExists($cookie, [
                            'isRaw', 'getValue', 'getName', 'getExpiresTime', 'getPath', 'getDomain', 'isSecure', 'isHttpOnly', 'getSameSite',
                        ])) {
                            $value = $cookie->isRaw() ? $cookie->getValue() : rawurlencode($cookie->getValue());
                            $response->cookie(
                                $cookie->getName(), $value, $cookie->getExpiresTime(), $cookie->getPath(), $cookie->getDomain(),
                                $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->getSameSite()
                            );
                        }
                    }
                }
            }
        }

        return $response;
    }
}
