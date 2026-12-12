<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Traits;

use DateInterval;
use DateTime;
use Larmias\Support\Traits\InteractsWithTime;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class InteractsWithTimeTest extends TestCase
{
    public function testSecondsUntilWithInteger(): void
    {
        $fixture = new InteractsWithTimeFixture();

        $this->assertSame(30, $fixture->delay(30));
        $this->assertSame(0, $fixture->delay('0'));
        $this->assertSame(-5, $fixture->delay(-5));
    }

    public function testSecondsUntilWithDateTime(): void
    {
        $fixture = new InteractsWithTimeFixture();
        $dateTime = (new DateTime())->setTimestamp(time() + 3600);

        $seconds = $fixture->delay($dateTime);
        $this->assertGreaterThanOrEqual(3598, $seconds);
        $this->assertLessThanOrEqual(3600, $seconds);
    }

    public function testSecondsUntilWithDateInterval(): void
    {
        $fixture = new InteractsWithTimeFixture();

        $hour = $fixture->delay(new DateInterval('PT1H'));
        $day = $fixture->delay(new DateInterval('P1D'));

        $this->assertGreaterThanOrEqual(3598, $hour);
        $this->assertLessThanOrEqual(3600, $hour);
        $this->assertGreaterThanOrEqual(86398, $day);
        $this->assertLessThanOrEqual(86400, $day);
    }
}

class InteractsWithTimeFixture
{
    use InteractsWithTime;

    public function delay(mixed $value): int
    {
        return $this->secondsUntil($value);
    }
}
