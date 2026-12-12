<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Time;

use DateTime as BaseDateTime;
use DateTimeZone;
use InvalidArgumentException;
use Larmias\Support\Time\Contracts\TimeInterface;
use Larmias\Support\Time\Date;
use Larmias\Support\Time\Moment;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;

use function json_encode;
use function time;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class MomentTest extends TestCase
{
    public function testFromString(): void
    {
        $moment = Moment::from('2024-01-02 03:04:05');

        $this->assertInstanceOf(TimeInterface::class, $moment);
        $this->assertSame('2024-01-02 03:04:05', $moment->format());
        $this->assertSame('2024-01-02 03:04:05', $moment->toDateTimeString());
        $this->assertSame('2024-01-02', $moment->toDateString());
        $this->assertSame('02', $moment->format('d'));
        $this->assertSame('Y-m-d H:i:s', $moment->getFormat());
    }

    public function testSameDayUsesTheReceiversTimeZone(): void
    {
        $local = Moment::parse('2024-01-01 00:30', new DateTimeZone('Asia/Shanghai'));
        self::assertTrue($local->isSameDay($local));
        self::assertTrue($local->isSameDay(new BaseDateTime('2023-12-31 16:30:00 UTC')));
        self::assertFalse($local->isSameDay(new BaseDateTime('2023-12-31 15:30:00 UTC')));
    }

    public function testCustomFormat(): void
    {
        $moment = Moment::from('2024-01-02 03:04:05', 'Y/m/d');

        $this->assertSame('Y/m/d', $moment->getFormat());
        $this->assertSame('2024/01/02', $moment->format());
        $this->assertSame('2024-01-02', $moment->setFormat('Y-m-d')->format());
    }

    public function testFromTimestamp(): void
    {
        $timestamp = 1704164645;

        foreach ([$timestamp, (string) $timestamp] as $value) {
            $moment = Moment::from($value);
            $this->assertSame($timestamp, $moment->getTimestamp());
            $this->assertSame(
                (new BaseDateTime())->setTimestamp($timestamp)->format('Y-m-d H:i:s'),
                $moment->format()
            );
        }

        $this->assertSame($timestamp, Moment::createFromTimestamp($timestamp)->getTimestamp());
    }

    public function testNow(): void
    {
        $this->assertLessThanOrEqual(1, abs(Moment::now()->getTimestamp() - time()));
    }

    public function testFromNativeDateTimeIsCopied(): void
    {
        $native = new BaseDateTime('2024-05-06 07:08:09');
        $moment = Moment::from($native);

        $moment->addDays(1);

        $this->assertSame('2024-05-06 07:08:09', $native->format('Y-m-d H:i:s'));
        $this->assertSame('2024-05-07 07:08:09', $moment->format());
    }

    public function testFromTimeInterfaceIsCopied(): void
    {
        $origin = Moment::from('2024-01-01 00:00:00');
        $copy = Moment::from($origin);

        $copy->addDays(1);

        $this->assertSame('2024-01-01 00:00:00', $origin->format());
        $this->assertSame('2024-01-02 00:00:00', $copy->format());
    }

    public function testCloneIsIndependent(): void
    {
        $moment = Moment::from('2024-01-01 00:00:00');
        $clone = clone $moment;
        $clone->addDays(1);

        $this->assertSame('2024-01-01 00:00:00', $moment->format());
        $this->assertSame('2024-01-02 00:00:00', $clone->format());
    }

    public function testAddAndSub(): void
    {
        $moment = Moment::from('2024-01-02 03:04:05');

        $this->assertSame('2024-01-04 03:04:05', $moment->addDays(2)->format());
        $this->assertSame('2024-01-03 03:04:05', $moment->subDays(1)->format());
        $this->assertSame('2024-01-03 04:04:05', $moment->addHours(1)->format());
        $this->assertSame('2024-01-03 04:04:15', $moment->addSeconds(10)->format());
        $this->assertSame('2024-01-03 04:03:15', $moment->subMinutes(1)->format());
        $this->assertSame('2024-02-03 04:03:15', $moment->addMonths(1)->format());
        $this->assertSame('2025-02-03 04:03:15', $moment->addYears(1)->format());
        $this->assertSame('2025-02-04 04:03:15', $moment->modify('+1 day')->format());
    }

    public function testDayBoundary(): void
    {
        $moment = Moment::from('2024-01-02 03:04:05');

        $this->assertSame('2024-01-02 00:00:00', $moment->startOfDay()->format());
        $this->assertSame('2024-01-02 23:59:59', $moment->endOfDay()->format());
        $this->assertSame('999999', $moment->format('u'));
    }

    public function testMonthBoundary(): void
    {
        $moment = Moment::from('2024-02-15 10:11:12');

        $this->assertSame('2024-02-01 00:00:00', $moment->startOfMonth()->format());
        $this->assertSame('2024-02-29 23:59:59', $moment->endOfMonth()->format());
    }

    public function testCompare(): void
    {
        $early = Moment::from('2024-01-01 00:00:00');
        $late = Moment::from('2024-01-02 00:00:00');

        $this->assertTrue($early->eq('2024-01-01 00:00:00'));
        $this->assertFalse($early->eq($late));
        $this->assertTrue($early->ne($late));
        $this->assertTrue($late->gt($early));
        $this->assertTrue($late->gte($early));
        $this->assertTrue($early->lt($late));
        $this->assertTrue($early->lte($early));
        $this->assertTrue($early->isBefore($late));
        $this->assertTrue($late->isAfter($early));
    }

    public function testDiff(): void
    {
        $early = Moment::from('2024-01-01 00:00:00');
        $late = Moment::from('2024-01-02 00:00:00');

        $this->assertSame(86400, $late->diffInSeconds($early));
        $this->assertSame(-86400, $early->diffInSeconds($late));
        $this->assertSame(1, $late->diffInDays($early));
        $this->assertSame(-1, $early->diffInDays($late));
    }

    public function testSameDay(): void
    {
        $moment = Moment::from('2024-01-01 08:00:00');

        $this->assertTrue($moment->isSameDay('2024-01-01 23:59:59'));
        $this->assertFalse($moment->isSameDay('2024-01-02 00:00:00'));
        $this->assertTrue(Moment::now()->isToday());
    }

    public function testScalarOutput(): void
    {
        $moment = Moment::from('2024-01-02 03:04:05');

        $this->assertSame('2024-01-02 03:04:05', $moment->castValue());
        $this->assertSame('2024-01-02 03:04:05', (string) $moment);
        $this->assertSame('"2024-01-02 03:04:05"', json_encode($moment));
    }

    public function testCustomFormatAppliesToScalarOutput(): void
    {
        $moment = Moment::from('2024-01-02 03:04:05', 'Y/m/d');

        $this->assertSame('2024/01/02', $moment->castValue());
        $this->assertSame('"2024/01/02"', json_encode($moment, JSON_UNESCAPED_SLASHES));
        $this->assertSame('2024-01-02 03:04:05', $moment->toDateTimeString());
    }

    public function testTimezone(): void
    {
        $moment = Moment::from('2024-01-02 03:04:05')->setTimezone('UTC');

        $this->assertSame('UTC', $moment->getTimezone()->getName());
        $this->assertSame('Europe/Berlin', Moment::now()->setTimezone('Europe/Berlin')->getTimezone()->getName());
    }

    public function testDateDefaultFormat(): void
    {
        $date = Date::from('2024-01-02 03:04:05');

        $this->assertInstanceOf(Moment::class, $date);
        $this->assertInstanceOf(Date::class, $date);
        $this->assertSame('Y-m-d', Date::getDefaultFormat());
        $this->assertSame('2024-01-02', $date->format());
        $this->assertSame('2024-01-02', $date->castValue());
    }

    public function testInvalidValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Moment::from('not a valid time');
    }
}
