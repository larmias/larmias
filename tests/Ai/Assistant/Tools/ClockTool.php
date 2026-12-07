<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Tools;

use DateTimeImmutable;
use DateTimeZone;
use Larmias\Ai\Agent\Tools\Tool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;
use Throwable;

use function trim;

/**
 * 时间工具：模型不知道「现在」是几点，必须真的读一次系统时间。
 */
class ClockTool extends Tool
{
    protected string $name = 'current_time';

    protected ?string $description = '获取指定时区的当前日期和时间。';

    public function __invoke(string $timezone = 'Asia/Shanghai'): string
    {
        $timezone = trim($timezone) !== '' ? trim($timezone) : 'Asia/Shanghai';

        try {
            $zone = new DateTimeZone($timezone);
        } catch (Throwable) {
            $timezone = 'Asia/Shanghai';
            $zone = new DateTimeZone($timezone);
        }

        return (new DateTimeImmutable('now', $zone))->format('Y-m-d H:i:s') . '（' . $timezone . '）';
    }

    protected function properties(): array
    {
        return [
            ToolProperty::make(
                name: 'timezone',
                type: PropertyType::STRING,
                description: 'IANA 时区名，例如 Asia/Shanghai，默认 Asia/Shanghai',
                required: false,
            ),
        ];
    }
}
