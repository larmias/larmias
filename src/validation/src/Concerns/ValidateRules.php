<?php

declare(strict_types=1);

namespace Larmias\Validation\Concerns;

use Larmias\Validation\ValidateUtils;
use Larmias\Validation\Validator;

/**
 * @mixin Validator
 */
trait ValidateRules
{
    /**
     * 验证字段指是否为空
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateRequired(string $field, mixed $value): bool
    {
        return ValidateUtils::isRequired($value);
    }

    protected function validateNullable(string $field, mixed $value): bool
    {
        return true;
    }

    protected function validatePresent(string $field, mixed $value): bool
    {
        return static::hasDataValue($this->data, $field);
    }

    protected function validateFilled(string $field, mixed $value): bool
    {
        return !static::hasDataValue($this->data, $field) || ValidateUtils::isRequired($value);
    }

    protected function validateRequiredIf(string $field, mixed $value, string $other, mixed $expected): bool
    {
        if (static::getDataValue($this->data, $other) == $expected) {
            return ValidateUtils::isRequired($value);
        }

        return true;
    }

    protected function validateRequiredWith(string $field, mixed $value, string ...$fields): bool
    {
        foreach ($fields as $item) {
            if (static::hasDataValue($this->data, $item) && ValidateUtils::isRequired(static::getDataValue($this->data, $item))) {
                return ValidateUtils::isRequired($value);
            }
        }

        return true;
    }

    protected function validateRequiredWithout(string $field, mixed $value, string ...$fields): bool
    {
        foreach ($fields as $item) {
            if (!static::hasDataValue($this->data, $item) || !ValidateUtils::isRequired(static::getDataValue($this->data, $item))) {
                return ValidateUtils::isRequired($value);
            }
        }

        return true;
    }

    /**
     * 验证字段是否为字符串
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateString(string $field, mixed $value): bool
    {
        return ValidateUtils::isString($value);
    }

    /**
     * 验证字段是否为数值
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateNumber(string $field, mixed $value): bool
    {
        return ValidateUtils::isNumber($value);
    }

    protected function validateNumeric(string $field, mixed $value): bool
    {
        return ValidateUtils::isNumeric($value);
    }

    /**
     * 验证字段是否为整数
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateInteger(string $field, mixed $value): bool
    {
        return ValidateUtils::isInteger($value);
    }

    /**
     * 验证字段是否为浮点数
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateFloat(string $field, mixed $value): bool
    {
        return ValidateUtils::isFloat($value);
    }

    /**
     * 验证字段是否为布尔值
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateBoolean(string $field, mixed $value): bool
    {
        return ValidateUtils::isBoolean($value);
    }

    /**
     * 验证字段是否为数组
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateArray(string $field, mixed $value): bool
    {
        return ValidateUtils::isArray($value);
    }

    protected function validateAlpha(string $field, mixed $value): bool
    {
        return ValidateUtils::isAlpha($value);
    }

    protected function validateAlphaNum(string $field, mixed $value): bool
    {
        return ValidateUtils::isAlphaNum($value);
    }

    protected function validateAlphaDash(string $field, mixed $value): bool
    {
        return ValidateUtils::isAlphaDash($value);
    }

    /**
     * 验证字段值是否不超过指定值
     * @param string $field
     * @param mixed $value
     * @param mixed $maxValue
     * @return bool
     */
    protected function validateMax(string $field, mixed $value, mixed $maxValue): bool
    {
        return ValidateUtils::max($this->getSize($field, $value), $maxValue);
    }

    /**
     * 验证字段值是否不小于指定值
     * @param string $field
     * @param mixed $value
     * @param mixed $minValue
     * @return bool
     */
    protected function validateMin(string $field, mixed $value, mixed $minValue): bool
    {
        return ValidateUtils::min($this->getSize($field, $value), $minValue);
    }

    /**
     * 验证字段值是否存在指定值中
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateIn(string $field, mixed $value, ...$args): bool
    {
        return ValidateUtils::in($value, ...$args);
    }

    /**
     * 验证字段值是否不存在指定值中
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateNotIn(string $field, mixed $value, ...$args): bool
    {
        return !$this->validateIn($field, $value, ...$args);
    }

    /**
     * 验证字段值是否在指定区间中
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateBetween(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0], $args[1])) {
            return false;
        }

        return ValidateUtils::between($this->getSize($field, $value), $args[0], $args[1]);
    }

    /**
     * 验证字段值是否不在指定区间中
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateNotBetween(string $field, mixed $value, ...$args): bool
    {
        return !$this->validateBetween($field, $value, ...$args);
    }

    /**
     * 验证字段值长度是否相等
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateLength(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0])) {
            return false;
        }

        return ValidateUtils::length($this->getSize($field, $value), $args[0]);
    }

    protected function validateSize(string $field, mixed $value, ...$args): bool
    {
        return $this->validateLength($field, $value, ...$args);
    }

    protected function validateDigits(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0])) {
            return false;
        }

        return ValidateUtils::digits($value, $args[0]);
    }

    protected function validateDigitsBetween(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0], $args[1])) {
            return false;
        }

        return ValidateUtils::digitsBetween($value, $args[0], $args[1]);
    }

    /**
     * 验证字段值是否相等
     * @param string $field
     * @param mixed $value
     * @param string|null $rule
     * @return bool
     */
    protected function validateConfirm(string $field, mixed $value, ?string $rule = null): bool
    {
        if ($rule === null) {
            $rule = $field . '_confirm';
        }

        return $value === static::getDataValue($this->data, $rule);
    }

    protected function validateSame(string $field, mixed $value, string $rule): bool
    {
        return $value === static::getDataValue($this->data, $rule);
    }

    /**
     * 验证字段值是否不相等
     * @param string $field
     * @param mixed $value
     * @param string|null $rule
     * @return bool
     */
    protected function validateDifferent(string $field, mixed $value, ?string $rule = null): bool
    {
        if ($rule === null) {
            $rule = $field . '_different';
        }

        return $value !== static::getDataValue($this->data, $rule);
    }

    /**
     * 验证字段值egt
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateEgt(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0])) {
            return false;
        }

        return ValidateUtils::compare($value, $args[0], '>=');
    }

    /**
     * 验证字段值gt
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateGt(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0])) {
            return false;
        }

        return ValidateUtils::compare($value, $args[0], '>');
    }

    /**
     * 验证字段值elt
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateElt(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0])) {
            return false;
        }

        return ValidateUtils::compare($value, $args[0], '<=');
    }

    /**
     * 验证字段值lt
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateLt(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0])) {
            return false;
        }

        return ValidateUtils::compare($value, $args[0], '<');
    }

    /**
     * 验证字段值eq
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateEq(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0])) {
            return false;
        }

        return ValidateUtils::compare($value, $args[0]);
    }

    /**
     * 验证字段是否为接受标识
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateAccepted(string $field, mixed $value): bool
    {
        return ValidateUtils::isAccepted($value);
    }

    /**
     * 验证字段是否是有效的日期
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateDate(string $field, mixed $value): bool
    {
        return ValidateUtils::isDate($value);
    }

    /**
     * 验证字段是否是有效的日期
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateDateFormat(string $field, mixed $value, ...$args): bool
    {
        if (!isset($args[0])) {
            return false;
        }

        return ValidateUtils::dateFormat($value, $args[0]);
    }

    /**
     * 验证字段是否为邮箱
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateEmail(string $field, mixed $value): bool
    {
        return ValidateUtils::isEmail($value);
    }

    /**
     * 验证字段是否为手机号码
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateMobile(string $field, mixed $value): bool
    {
        return ValidateUtils::isMobile($value);
    }

    /**
     * 验证字段是否为身份证号
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateIdCard(string $field, mixed $value): bool
    {
        return ValidateUtils::isIdCard($value);
    }

    /**
     * 验证字段是否为URL
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateUrl(string $field, mixed $value): bool
    {
        return ValidateUtils::isUrl($value);
    }

    /**
     * 验证字段是否为IP
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateIp(string $field, mixed $value): bool
    {
        return ValidateUtils::isIp($value);
    }

    /**
     * 验证字段是否为邮编
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateZip(string $field, mixed $value): bool
    {
        return ValidateUtils::isZip($value);
    }

    /**
     * 验证字段是否为MAC ADDR
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function validateMacAddr(string $field, mixed $value): bool
    {
        return ValidateUtils::isMacAddr($value);
    }

    /**
     * 正则表达式验证字段是否正确
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateRegex(string $field, mixed $value, ...$args): bool
    {
        return ValidateUtils::regex($value, ...$args);
    }

    protected function validateJson(string $field, mixed $value): bool
    {
        return ValidateUtils::isJson($value);
    }

    protected function validateUuid(string $field, mixed $value): bool
    {
        return ValidateUtils::isUuid($value);
    }

    protected function validateDistinct(string $field, mixed $value): bool
    {
        return ValidateUtils::distinct($value);
    }

    /**
     * 验证字段是否为有效的URL
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateActiveUrl(string $field, mixed $value, ...$args): bool
    {
        return ValidateUtils::isActiveUrl($value);
    }

    /**
     * 验证字段是否为文件
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateFile(string $field, mixed $value, ...$args): bool
    {
        return ValidateUtils::isFile($value);
    }

    /**
     * 验证字段是否为图片
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateImage(string $field, mixed $value, ...$args): bool
    {
        return ValidateUtils::isImage($value);
    }

    /**
     * 验证字段文件MIME
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateFileMime(string $field, mixed $value, ...$args): bool
    {
        return ValidateUtils::checkFileMime($value, $args);
    }

    /**
     * 验证字段文件后缀
     * @param string $field
     * @param mixed $value
     * @param ...$args
     * @return bool
     */
    protected function validateFileExt(string $field, mixed $value, ...$args): bool
    {
        return ValidateUtils::checkFileExt($value, $args);
    }

    /**
     * 获取验证的字段长度
     * @param string $field
     * @param mixed $value
     * @return int|float
     */
    protected function getSize(string $field, mixed $value): int|float
    {
        return ValidateUtils::getSize($value, $this->hasRule($field, ['number', 'numeric', 'integer', 'float']));
    }
}
