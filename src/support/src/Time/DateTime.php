<?php

declare(strict_types=1);

namespace Larmias\Support\Time;

use Larmias\Contracts\Castable;
use DateTime as BaseDateTime;

class DateTime implements Castable
{
    protected BaseDateTime $dateTime;

    protected string $format = 'Y-m-d H:i:s';

    public function __construct(mixed $value = null)
    {
        if (!is_null($value)) {
            $this->setValue($value);
        }
    }

    public static function from(mixed $value, ?string $format = null): static
    {
        $object = new static();
        $object->setValue($value);
        if ($format) {
            $object->setFormat($format);
        }
        return $object;
    }

    public function setValue(mixed $value): self
    {
        if (is_numeric($value)) {
            $this->dateTime = (new BaseDateTime)->setTimestamp($value);
        } else {
            $this->dateTime = $value instanceof BaseDateTime ? $value : new BaseDateTime($value);
        }
        return $this;
    }

    public function getDateTime(): BaseDateTime
    {
        return $this->dateTime;
    }

    public function setDateTime(BaseDateTime $dateTime): self
    {
        $this->dateTime = $dateTime;
        return $this;
    }

    public function setFormat(string $format): self
    {
        $this->format = $format;
        return $this;
    }

    public function format(?string $format = null): string
    {
        $format = $format ?: $this->format;
        return $this->dateTime->format($format);
    }

    public function getTimestamp(): int
    {
        return $this->dateTime->getTimestamp();
    }

    public function castValue(): mixed
    {
        return $this->format();
    }
}