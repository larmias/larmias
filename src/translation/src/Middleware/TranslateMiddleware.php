<?php

declare(strict_types=1);

namespace Larmias\Translation\Middleware;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\TranslatorInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class TranslateMiddleware implements MiddlewareInterface
{
    /**
     * @var string|null
     */
    protected ?string $headerVar = null;

    /**
     * @var string|null
     */
    protected ?string $cookieVar = null;

    /**
     * @var string|null
     */
    protected ?string $requestVar = null;

    /**
     * @param TranslatorInterface $translator
     * @param ConfigInterface $config
     */
    public function __construct(protected TranslatorInterface $translator, protected ConfigInterface $config)
    {
        $this->headerVar = $this->headerVar ?: $this->config->get('translation.header_var', 'larmias_lang');
        $this->cookieVar = $this->cookieVar ?: $this->config->get('translation.cookie_var', 'larmias-lang');
        $this->requestVar = $this->requestVar ?: $this->config->get('translation.request_var', 'lang');
    }

    /**
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $lang = $this->detectLang($request);
        if (!empty($lang)) {
            $this->translator->setLocale($lang);
        }

        return $handler->handle($request);
    }

    /**
     * @param ServerRequestInterface $request
     * @return string
     */
    protected function detectLang(ServerRequestInterface $request): string
    {
        if (!empty($lang = $request->getQueryParams()[$this->requestVar] ?? '')) {
            return $lang;
        }

        if (!empty($lang = $request->getParsedBody()[$this->requestVar] ?? '')) {
            return $lang;
        }

        if (!empty($lang = $request->getHeaderLine($this->headerVar))) {
            return $lang;
        }

        if (!empty($lang = $request->getCookieParams()[$this->cookieVar] ?? '')) {
            return $lang;
        }

        if (!empty($lang = $request->getHeaderLine('accept-language'))) {
            $match = preg_match('/^([a-z\d\-]+)/i', $lang, $matches);
            if ($match) {
                return strtolower($matches[1]);
            }
        }

        return '';
    }
}