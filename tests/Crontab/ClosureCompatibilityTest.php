<?php

declare(strict_types=1);

namespace LarmiasTest\Crontab;

use Larmias\Crontab\Crontab;
use Larmias\Task\Task;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ClosureCompatibilityTest extends TestCase
{
    public function testCurrentAndLegacyPayloads(): void
    {
        $suffix = "\xff";
        $handler = static fn (string $value) => $value . $suffix;
        $cron = (new Crontab('* * * * *', $handler))->setExecuteTime(1);
        foreach ([new Task($handler), $cron] as $task) {
            $data = json_decode(json_encode($task, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame("ok\xff", ($task::parse($data)->getHandler())('ok'));

            // Opis 3.x SerializableClosure wire format.
            $legacy = serialize(['self' => 'legacy', 'function' => 'static function ($n) { return $n + 1; }']);
            $data['handler'] = ['type' => 'closure', 'handler' => 'C:32:"Opis\Closure\SerializableClosure":' . strlen($legacy) . ':{' . $legacy . '}'];
            self::assertSame(5, ($task::parse($data)->getHandler())(4));
        }
    }
}
