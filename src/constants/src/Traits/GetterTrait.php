<?php

declare(strict_types=1);

namespace Larmias\Constants\Traits;

use BackedEnum;
use Larmias\Constants\Annotation\Dict;
use Larmias\Constants\Annotation\Text;
use Larmias\Constants\Exceptions\ConstantsException;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\TranslatorInterface;
use ReflectionClass;
use function array_merge;
use function str_starts_with;

trait GetterTrait
{
    public static function getValue(string $method, array $args): mixed
    {
        if (!str_starts_with($method, 'get')) {
            throw new ConstantsException('The function is not defined.');
        }

        if (empty($args)) {
            throw new ConstantsException('The Arguments is required.');
        }

        $name = strtolower(substr($method, 3));
        $value = $args[0];

        $result = static::all()[$value][$name] ?? null;

        if (is_string($result)) {
            return static::translate($result, $args[1] ?? [], $args[2] ?? null);
        }

        return $result;
    }

    protected static function translate(string $key, array $vars = [], ?string $locale = null): string
    {
        if (!ApplicationContext::hasContainer() || !ApplicationContext::getContainer()->has(TranslatorInterface::class)) {
            return $key;
        }
        /** @var TranslatorInterface $translator */
        $translator = ApplicationContext::getContainer()->get(TranslatorInterface::class);
        return $translator->trans($key, $vars, $locale);
    }


    public static function all(): array
    {
        static $data = [];
        $class = static::class;
        if (!isset($data[$class])) {
            $data = [];
            $reflection = new ReflectionClass($class);
            foreach ($reflection->getReflectionConstants() as $reflectionConstant) {
                $attributes = $reflectionConstant->getAttributes();
                foreach ($attributes as $item) {
                    $attribute = $item->newInstance();
                    $value = $reflectionConstant->getValue();
                    if ($reflectionConstant->isEnumCase()) {
                        $value = $value instanceof BackedEnum ? $value->value : $value->name;
                    }
                    if (!isset($data[$value])) {
                        $data[$value] = [];
                    }
                    if ($attribute instanceof Dict) {
                        $data[$value] = array_merge($data[$value], $attribute->value);
                    } else if ($attribute instanceof Text) {
                        $data[$value]['text'] = $attribute->text;
                    }
                }
            }
            $data[$class] = $data;
        }
        return $data[$class];
    }
}