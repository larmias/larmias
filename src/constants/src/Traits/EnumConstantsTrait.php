<?php

declare(strict_types=1);

namespace Larmias\Constants\Traits;

use Larmias\Constants\Exceptions\ConstantsException;
use BackedEnum;
use UnitEnum;
use function is_subclass_of;

/**
 * @method static mixed getText(mixed $value, ...$args)
 */
trait EnumConstantsTrait
{
    use GetterTrait;

    /**
     * @throws ConstantsException
     */
    public function __call(string $method, array $arguments): array|string
    {
        if ($this instanceof BackedEnum) {
            $code = $this->value;
        } else if ($this instanceof UnitEnum) {
            $code = $this->name;
        }

        if (!isset($code)) {
            throw new ConstantsException('This trait must in enum');
        }

        return static::getValue($method, [$code, ...$arguments]);
    }

    /**
     * @throws ConstantsException
     */
    public static function __callStatic(string $method, array $arguments): array|string
    {
        if (!is_subclass_of(static::class, UnitEnum::class)) {
            throw new ConstantsException('This trait must in enum');
        }

        if (!empty($arguments)) {
            if ($arguments[0] instanceof BackedEnum) {
                $arguments[0] = $arguments[0]->value;
            } elseif ($arguments[0] instanceof UnitEnum) {
                $arguments[0] = $arguments[0]->name;
            }
        }
        return static::getValue($method, $arguments);
    }
}