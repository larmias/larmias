<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use Larmias\Contracts\ProtocolInterface;
use RuntimeException;

class Protocol implements ProtocolInterface
{
    private StreamParser $parser;
    private ?Response $response = null;
    private int $received = 0;

    public function __construct(private bool $head = false)
    {
        $this->parser = new StreamParser($head, false);
    }

    /** ProtocolHandler supplies the accumulated bytes until the frame is complete. */
    public function input(mixed $data): int
    {
        $this->push(substr((string)$data, $this->received));
        return $this->parser->isComplete() ? $this->received - $this->parser->remainingBytes() : 0;
    }

    public function push(string $bytes): bool
    {
        $this->received += strlen($bytes);
        foreach ($this->parser->push($bytes) as $event) {
            if ($event instanceof Response) {
                $this->response = $event;
            } else {
                $this->response->getBody()->write($event);
            }
        }
        return $this->parser->isComplete();
    }

    public function finish(): void
    {
        $this->parser->finish();
    }

    public function pack(mixed $data): string
    {
        return (string)$data;
    }

    public function unpack(string $data): Response
    {
        if (!$this->parser->isComplete() || $this->response === null) {
            throw new RuntimeException('Incomplete HTTP response');
        }
        $response = $this->response;
        $response->getBody()->rewind();
        $this->response = null;
        $this->received = 0;
        $this->parser = new StreamParser($this->head, false);
        return $response;
    }
}
