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
     * 自动时间写入
     * @var bool
     */
    protected bool $autoWriteTimestamp = true;

    /**
     * 创建时间字段
     * @var string|null
     */
    protected ?string $createTimeField = 'create_time';

    /**
     * 修改时间字段
     * @var string|null
     */
    protected ?string $updateTimeField = 'update_time';

    /**
     * 时间写入类型
     * @var string|null
     */
    protected ?string $autoWriteTimestampFieldType = null;

    /**
     * 检查数据写入
     * @param array $data
     * @param bool $isUpdate
     * @return void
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

    /**
     * 检查时间写入
     * @param array $data
     * @param bool $isUpdate
     * @return bool
     */
    protected function checkTimeStampWrite(array &$data, bool $isUpdate = false): bool
    {
        if (!$this->autoWriteTimestamp) {
            return false;
        }

        if ($this->createTimeField && !$isUpdate) {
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
     * 获取写入时间
     */
    protected function getTimestamp(?string $field = null): string|int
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

    /**
     * @return string|null
     */
    public function getCreateTimeField(): ?string
    {
        return $this->createTimeField;
    }

    /**
     * @return string|null
     */
    public function getUpdateTimeField(): ?string
    {
        return $this->updateTimeField;
    }
}