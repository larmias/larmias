<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Larmias\Ai\Http\LarmiasStream;
use LarmiasTest\Ai\Fixtures\FakeChannel;
use LarmiasTest\Ai\Fixtures\FakeClient;
use NeuronAI\HttpClient\HttpRequest;

$channel = new class extends FakeChannel {
    public LarmiasStream $stream;
    public function pop(float $timeout = -1): mixed
    {
        $this->stream->write("}\nlast");
        return true;
    }
};
$stream = new LarmiasStream(HttpRequest::post('http://localhost/', []), new FakeClient(), $channel);
$channel->stream = $stream;
$stream->write('{');
$lines = [$stream->readLine(), $stream->readLine(), $stream->eof()];
$stream->close();
$lines[] = $stream->read(1);
echo json_encode($lines, JSON_THROW_ON_ERROR);
