<?php

declare(strict_types=1);

namespace LarmiasTest\Support\Time;

use DateTime as BaseDateTime;
use Larmias\Contracts\Castable;
use Larmias\Support\Time\Date;
use Larmias\Support\Time\DateTime;
use Larmias\Support\Time\Timestamp;
use LarmiasTest\Support\TestCase;

class DateTimeTest extends TestCase
{
    public function testDateTimeFromString(): void
    {
        $dateTime = DateTime::from('2024-01-02 03:04:05');

        $this->assertInstanceOf(DateTime::class, $dateTime);
        $this->assertInstanceOf(Castable::class, $dateTime);
        $this->assertSame('2024-01-02 03:04:05', $dateTime->format());
        $this->assertSame('2024-01-02 03:04:05', $dateTime->castValue());
        $this->assertSame('02', $dateTime->format('d'));
    }

    public function testDateTimeWithCustomFormat(): void
    {
        $dateTime = DateTime::from('2024-01-02 03:04:05', 'Y/m/d');

        $this->assertSame('2024/01/02', $dateTime->format());
        $this->assertSame('2024-01-02', $dateTime->setFormat('Y-m-d')->format());
    }

    public function testDateTimeFromTimestamp(): void
    {
        $timestamp = 1704164645;
        $dateTime = DateTime::from($timestamp);

        $this->assertSame($timestamp, $dateTime->getTimestamp());
        $this->assertSame((new BaseDateTime())->setTimestamp($timestamp)->format('Y-m-d H:i:s'), $dateTime->format());
    }

    public function testSetValueAndSetDateTime(): void
    {
        $dateTime = new DateTime();
        $this->assertSame($dateTime, $dateTime->setValue('2024-01-02 03:04:05'));

        $baseDateTime = new BaseDateTime('2025-06-07 08:09:10');
        $this->assertSame($dateTime, $dateTime->setDateTime($baseDateTime));
        $this->assertSame($baseDateTime, $dateTime->getDateTime());
        $this->assertSame('2025-06-07 08:09:10', $dateTime->format());

        $dateTime->setValue($baseDateTime);
        $this->assertSame('2025-06-07 08:09:10', $dateTime->format());
    }

    public function testDateDefaultFormat(): void
    {
        $date = Date::from('2024-01-02 03:04:05');

        $this->assertInstanceOf(DateTime::class, $date);
        $this->assertSame('2024-01-02', $date->format());
        $this->assertSame('2024-01-02', $date->castValue());
    }

    public function testTimestampCastValue(): void
    {
        $value = '2024-01-02 03:04:05';
        $timestamp = Timestamp::from($value);
        $expected = (new BaseDateTime($value))->getTimestamp();

        $this->assertSame($expected, $timestamp->castValue());
        $this->assertSame($expected, $timestamp->getTimestamp());
        $this->assertIsInt($timestamp->castValue());
    }
}
