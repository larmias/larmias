<?php

declare(strict_types=1);

namespace LarmiasTest\SharedMemory;

use Larmias\SharedMemory\Exceptions\ClientException;
use Larmias\SharedMemory\Exceptions\CommandException;
use Larmias\SharedMemory\Message\Command;
use Larmias\SharedMemory\Message\Result;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class MessageTest extends TestCase
{
    public function testCommandRoundTrip(): void
    {
        $raw = Command::build('str:set', ['key', 'value']);
        $command = Command::parse($raw);

        $this->assertSame('str:set', $command->name);
        $this->assertSame(['key', 'value'], $command->args);
    }

    public function testCommandParseWithoutArgs(): void
    {
        $command = Command::parse('{"name":"ping"}');

        $this->assertSame('ping', $command->name);
        $this->assertSame([], $command->args);
        $this->assertNull($command->id);
    }

    public function testCommandWithRequestId(): void
    {
        $command = Command::parse(Command::build('str:get', ['key'], 'req-1'));

        $this->assertSame('str:get', $command->name);
        $this->assertSame('req-1', $command->id);
    }

    public function testCommandParseInvalidJson(): void
    {
        $this->expectException(CommandException::class);
        Command::parse('PING');
    }

    public function testCommandParseMissingName(): void
    {
        $this->expectException(CommandException::class);
        Command::parse('{"args":[]}');
    }

    public function testCommandParseInvalidArgs(): void
    {
        $this->expectException(CommandException::class);
        Command::parse('{"name":"ping","args":"invalid"}');
    }

    public function testCommandEncodeInvalidUtf8(): void
    {
        $raw = Command::build('str:set', ['key', "\xB1\x31"]);

        $this->assertIsString($raw);
        $this->assertSame('str:set', Command::parse($raw)->name);
    }

    public function testResultRoundTrip(): void
    {
        $raw = Result::build(['type' => 'message', 'data' => 'hello']);
        $result = Result::parse($raw);

        $this->assertTrue($result->success);
        $this->assertSame(['type' => 'message', 'data' => 'hello'], $result->data);
        $this->assertNull($result->id);
    }

    public function testResultWithRequestId(): void
    {
        $result = Result::parse(Result::build('ok', true, 'req-1'));

        $this->assertSame('ok', $result->data);
        $this->assertTrue($result->success);
        $this->assertSame('req-1', $result->id);
    }

    public function testResultParseInvalidJson(): void
    {
        $this->expectException(ClientException::class);
        Result::parse('PONG');
    }

    public function testResultParseMissingData(): void
    {
        $this->expectException(ClientException::class);
        Result::parse('{"success":true}');
    }
}
