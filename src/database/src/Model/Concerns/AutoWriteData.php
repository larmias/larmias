<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use Larmias\Database\Model;
use RuntimeException;

use function time;

/**
 * @mixin Model
 */
trait AutoWriteData
{
    /**
     * 自动时间写入.
     */
    protected bool $autoWriteTimestamp = true;

    /**
     * 创建时间字段.
     */
    protected ?string $createTimeField = 'create_time';

    /**
     * 修改时间字段.
     */
    protected ?string $updateTimeField = 'update_time';

    /**
     * 时间写入类型.
     */
    protected ?string $autoWriteTimestampFieldType = null;

    /**
     * 检查数据写入.
     * @param array<mixed> $data
     */
    public function checkDataWrite(array &$data, bool $isUpdate = false): void
    {
        $this->checkTimeStampWrite($data, $isUpdate);
        foreach ($data as $key => $value) {
            $castType = $this->getCastExpression($key);
            if ($castType !== null) {
                $data[$key] = $this->castWriteValue($castType, $value);
            }
        }
    }

    public function getCreateTimeField(): ?string
    {
        return $this->createTimeField;
    }

    public function getUpdateTimeField(): ?string
    {
        return $this->updateTimeField;
    }

    /**
     * 检查时间写入.
     * @param array<mixed> $data
     */
    protected function checkTimeStampWrite(array &$data, bool $isUpdate = false): bool
    {
        if (! $this->autoWriteTimestamp) {
            return false;
        }

        if ($this->createTimeField && ! $isUpdate) {
            $data[$this->createTimeField] = $this->getTimestamp($this->createTimeField);
            $this->setDataValue($this->createTimeField, $data[$this->createTimeField]);
        }

        if ($this->updateTimeField && $isUpdate) {
            $data[$this->updateTimeField] = $this->getTimestamp($this->updateTimeField);
            $this->setDataValue($this->updateTimeField, $data[$this->updateTimeField]);
        }

        return true;
    }

    /**
     * 获取写入时间.
     */
    protected function getTimestamp(?string $field = null): int|string
    {
        $nowTime = time();
        $type = $field ? $this->getCastExpression($field) : null;
        $type ??= $this->autoWriteTimestampFieldType;

        if ($type === null) {
            throw new RuntimeException('getTimestamp autoWriteTimestampFieldType parse error');
        }

        [$bareType] = $this->splitCastType($type);

        return match ($bareType) {
            'date', 'datetime', 'timestamp' => $this->castToTimeValue($nowTime, $type),
            'int', 'integer' => $nowTime,
            default => throw new RuntimeException('getTimestamp autoWriteTimestampFieldType parse error'),
        };
    }
}
