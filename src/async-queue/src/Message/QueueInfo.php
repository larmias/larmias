<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Message;

use Larmias\AsyncQueue\Contracts\QueueInfoInterface;

/**
 * @phpstan-consistent-constructor
 */
class QueueInfo implements QueueInfoInterface
{
    /**
     * @var int
     */
    public int $waiting = 0;

    /**
     * @var int
     */
    public int $delayed = 0;

    /**
     * @var int
     */
    public int $failed = 0;

    /**
     * @var int
     */
    public int $timeout = 0;

    public int $processing = 0;

    public function __construct()
    {
    }

    /**
     * @param array $data
     * @return QueueInfoInterface
     */
    public static function fromArray(array $data): QueueInfoInterface
    {
        $object = new static();
        foreach ($data as $key => $value) {
            if (property_exists($object, $key)) {
                $object->{$key} = (int)$value;
            }
        }

        return $object;
    }

    /**
     * @deprecated use fromArray() instead.
     * @param array $data
     * @return QueueInfoInterface
     */
    public static function formArray(array $data): QueueInfoInterface
    {
        return static::fromArray($data);
    }

    /**
     * @return int
     */
    public function getWaiting(): int
    {
        return $this->waiting;
    }

    /**
     * @param int $waiting
     */
    public function setWaiting(int $waiting): void
    {
        $this->waiting = $waiting;
    }

    /**
     * @return int
     */
    public function getDelayed(): int
    {
        return $this->delayed;
    }

    /**
     * @param int $delayed
     */
    public function setDelayed(int $delayed): void
    {
        $this->delayed = $delayed;
    }

    /**
     * @return int
     */
    public function getFailed(): int
    {
        return $this->failed;
    }

    /**
     * @param int $failed
     */
    public function setFailed(int $failed): void
    {
        $this->failed = $failed;
    }

    /**
     * @return int
     */
    public function getTimeout(): int
    {
        return $this->timeout;
    }

    /**
     * @param int $timeout
     */
    public function setTimeout(int $timeout): void
    {
        $this->timeout = $timeout;
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}