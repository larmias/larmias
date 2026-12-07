<?php

declare(strict_types=1);

namespace Larmias\VarDumper\Exceptions\Handler;

use Larmias\Contracts\ContextInterface;
use Larmias\ExceptionHandler\ExceptionHandler as BaseExceptionHandler;
use Larmias\Http\Message\Stream;
use Larmias\VarDumper\Dumper\HtmlDumper;
use Larmias\VarDumper\Exceptions\VarDumperException;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use function Larmias\Support\format_exception;
use function Larmias\Support\println;

class VarDumperExceptionHandler extends BaseExceptionHandler
{
    public function __construct(protected ContextInterface $context)
    {
    }

    /**
     * @param VarDumperException $e
     * @param mixed $result
     * @param mixed|null $args
     * @return ResponseInterface
     * @throws Throwable
     */
    public function handle(Throwable $e, mixed $result, mixed $args = null): ResponseInterface
    {
        try {
            $this->stopPropagation();
            /** @var ResponseInterface $response */
            $response = $this->context->get(ResponseInterface::class);
            $htmlDumper = new HtmlDumper();
            return $response->withAddedHeader('content-type', 'text/html; charset=utf-8')
                ->withBody(Stream::create($htmlDumper->format($e->getVars())));
        } catch (Throwable $e) {
            println(format_exception($e));
            throw $e;
        }
    }

    /**
     * @param Throwable $e
     * @return bool
     */
    public function isValid(Throwable $e): bool
    {
        return $e instanceof VarDumperException;
    }
}