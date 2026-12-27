<?php

declare(strict_types=1);

namespace Larmias\Validation;

use Larmias\Contracts\TranslatorInterface;
use Larmias\Collection\Arr;
use Larmias\Contracts\Validator\ValidatorException;
use Larmias\Validation\Concerns\ValidateRules;
use Larmias\Validation\Exceptions\RuleException;
use Larmias\Contracts\ValidatorInterface;
use Larmias\Stringable\Str;
use Closure;
use function array_unshift;
use function array_merge;
use function in_array;
use function is_array;
use function is_string;
use function explode;
use function method_exists;
use function call_user_func;
use function call_user_func_array;

class Validator implements ValidatorInterface
{
    use ValidateRules;

    /**
     * @var array
     */
    protected static array $maker = [];

    /**
     * @var RuleSet[]
     */
    protected array $rules = [];

    /**
     * @var array
     */
    protected array $scenes = [];

    /**
     * @var array
     */
    protected array $errors = [];

    /**
     * @var bool
     */
    protected bool $failException = true;

    /**
     * @var bool
     */
    protected bool $batch = false;

    /**
     * @var array|null
     */
    protected ?array $validateData = null;

    /**
     * @var callable[]
     */
    protected array $validateHandlers = [];

    /**
     * @var array
     */
    protected array $validateMessages = [
        'required' => ':attribute required',
        'requiredIf' => ':attribute required',
        'requiredWith' => ':attribute required',
        'requiredWithout' => ':attribute required',
        'present' => ':attribute must be present',
        'filled' => ':attribute must not be empty',
        'nullable' => ':attribute verification failed',
        'number' => ':attribute must be numeric',
        'numeric' => ':attribute must be numeric',
        'string' => ':attribute must be numeric',
        'integer' => ':attribute must be integer',
        'float' => ':attribute must be float',
        'boolean' => ':attribute must be bool',
        'array' => ':attribute must be a array',
        'max' => 'max size of :attribute must be :rule',
        'min' => 'min size of :attribute must be :rule',
        'in' => ':attribute must be in :rule',
        'notIn' => ':attribute be not in :rule',
        'between' => ':attribute must between :0 - :1',
        'notBetween' => ':attribute not between :0 - :1',
        'length' => 'size of :attribute must be :rule',
        'size' => 'size of :attribute must be :rule',
        'confirm' => ':attribute out of accord with :2',
        'same' => ':attribute must be same with :rule',
        'different' => ':attribute cannot be same with :2',
        'egt' => ':attribute must greater than or equal :rule',
        'gt' => ':attribute must greater than :rule',
        'elt' => ':attribute must less than or equal :rule',
        'lt' => ':attribute must less than :rule',
        'eq' => ':attribute must equal :rule',
        'accepted' => ':attribute must be yes,on or 1',
        'date' => ':attribute not a valid datetime',
        'dateFormat' => ':attribute must be dateFormat of :rule',
        'email' => ':attribute not a valid email address',
        'mobile' => ':attribute not a valid mobile',
        'idCard' => ':attribute not a valid idCard',
        'url' => ':attribute not a valid url',
        'activeUrl' => ':attribute not a valid activeUrl',
        'ip' => ':attribute not a valid ip',
        'zip' => ':attribute not a valid zip',
        'macAddr' => ':attribute not a valid macAddr',
        'regex' => ':attribute not a valid regex',
        'alpha' => ':attribute must be alpha',
        'alphaDash' => ':attribute must be alpha dash',
        'alphaNum' => ':attribute must be alpha numeric',
        'digits' => ':attribute must be :rule digits',
        'digitsBetween' => ':attribute digits must between :0 - :1',
        'json' => ':attribute not a valid json',
        'uuid' => ':attribute not a valid uuid',
        'distinct' => ':attribute must be distinct',
        'file' => ':attribute not a valid file',
        'image' => ':attribute not a valid image',
        'fileMime' => ':attribute not a valid fileMime',
        'fileExt' => ':attribute not a valid fileExt',
        'default_message' => ':attribute verification failed',
    ];

    /**
     * @var string|null
     */
    protected ?string $currentScene = null;

    /**
     * @var array
     */
    protected array $only = [];

    /**
     * @var array
     */
    protected array $except = [];

    /**
     * @var array
     */
    protected array $append = [];

    /**
     * @var array
     */
    protected array $remove = [];

    /**
     * @var TranslatorInterface
     */
    protected TranslatorInterface $translator;

    /**
     * Validator constructor.
     * @param array $data
     * @param array $rules
     * @param array $messages
     * @param array $attributes
     */
    public function __construct(protected array $data = [], array $rules = [], protected array $messages = [], protected array $attributes = [])
    {
        $this->rule($rules);

        foreach (static::$maker as $maker) {
            $maker($this);
        }
    }

    /**
     * @param Closure $maker
     * @return void
     */
    public static function maker(Closure $maker): void
    {
        static::$maker[] = $maker;
    }

    /**
     * @param array $data
     * @param array $rules
     * @param array $messages
     * @param array $attributes
     * @return Validator
     */
    public static function make(array $data = [], array $rules = [], array $messages = [], array $attributes = []): Validator
    {
        return new static($data, $rules, $messages, $attributes);
    }

    /**
     * @param TranslatorInterface $translator
     * @return self
     */
    public function setTranslator(TranslatorInterface $translator): self
    {
        $this->translator = $translator;
        return $this;
    }

    /**
     * @return array
     */
    public function validated(): array
    {
        if ($this->validateData === null) {
            $this->passes();
        }
        return $this->validateData;
    }

    /**
     * 验证
     * @return bool
     */
    public function passes(): bool
    {
        $errors = [];
        $checkEnd = false;
        $validateData = [];
        if ($this->currentScene && $this->hasScene($this->currentScene)) {
            call_user_func($this->getScene($this->currentScene));
        }
        $rules = array_map(fn(RuleSet $rules) => clone $rules, $this->rules);
        foreach ($rules as $field => $ruleList) {
            if ($checkEnd) {
                break;
            }
            if (!empty($this->only) && !in_array($field, $this->only)) {
                continue;
            }
            if (!empty($this->except) && in_array($field, $this->except)) {
                continue;
            }
            if (isset($this->append[$field])) {
                $ruleList->merge($this->append[$field]);
            }

            $hasRequired = $ruleList->has('required');
            if ($hasRequired && $this->isRemoveRule($field, 'required')) {
                $hasRequired = false;
            }
            $values = static::getDataSet($this->data, $field);
            if (empty($values) && $this->shouldValidateEmptyField($field, $ruleList)) {
                $values = [static::getDataValue($this->data, $field)];
            }
            if ($ruleList->has('distinct') && !str_contains($field, '*')) {
                $values = [static::getDataValue($this->data, $field)];
            }
            Arr::set($validateData, $field, str_contains($field, '*') ? $values : ($values[0] ?? null));
            foreach ($values as $value) {
                /** @var Rule $rule */
                foreach ($ruleList as $rule) {
                    $ruleName = $rule->getName();
                    if (!$this->shouldValidateRule($ruleName, $hasRequired, $value, $ruleList->has('nullable'))) {
                        continue;
                    }
                    $checkValue = $ruleName === 'distinct' && str_contains($field, '*') ? $values : $value;
                    $check = $this->checkRule($rule, $field, $checkValue);
                    if (!$check) {
                        $errors[$field][] = $this->getValidateMessage($rule, $field);
                        if (Arr::has($validateData, $field)) {
                            Arr::forget($validateData, $field);
                        }
                        if (!$this->batch) {
                            $checkEnd = true;
                        }
                    }
                    if ($checkEnd) {
                        break;
                    }
                }
            }
        }
        $this->errors = $errors;
        $this->validateData = $validateData;
        $result = empty($this->errors);
        if (!$result && $this->failException) {
            throw new ValidatorException($this);
        }
        return $result;
    }

    /**
     * 验证是否失败
     * @return bool
     */
    public function fails(): bool
    {
        return !$this->passes();
    }

    /**
     * @param Rule $rule
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    protected function checkRule(Rule $rule, string $field, mixed $value): bool
    {
        $name = $rule->getName();
        $args = $rule->getArgs();
        if ($this->isRemoveRule($field, $name)) {
            return true;
        }

        if ($args instanceof Closure) {
            return $args($field, $value);
        }

        $method = 'validate' . Str::studly($name);
        array_unshift($args, $value);
        array_unshift($args, $field);

        if (isset($this->validateHandlers[$name])) {
            return call_user_func_array($this->validateHandlers[$name], $args);
        }

        if (method_exists($this, $method)) {
            return call_user_func_array([$this, $method], $args);
        }

        throw new RuleException('rule is not exists:' . $name, $rule);
    }

    protected function isRemoveRule(string $field, string $rule): bool
    {
        if (isset($this->remove[$field])) {
            $removeRules = $this->remove[$field];
            if (in_array($rule, $removeRules)) {
                return true;
            }
        }

        return false;
    }

    protected function shouldValidateEmptyField(string $field, RuleSet $ruleList): bool
    {
        if ($ruleList->has(['required', 'present'])) {
            return true;
        }

        if ($ruleList->has('filled') && static::hasDataValue($this->data, $field)) {
            return true;
        }

        foreach ($ruleList as $rule) {
            $args = $rule->getArgs();
            if ($args instanceof Closure) {
                continue;
            }

            $name = $rule->getName();
            if ($name === 'requiredIf' && isset($args[0], $args[1]) && static::getDataValue($this->data, (string)$args[0]) == $args[1]) {
                return true;
            }

            if ($name === 'requiredWith') {
                foreach ($args as $arg) {
                    if (static::hasDataValue($this->data, (string)$arg) && ValidateUtils::isRequired(static::getDataValue($this->data, (string)$arg))) {
                        return true;
                    }
                }
            }

            if ($name === 'requiredWithout') {
                foreach ($args as $arg) {
                    if (!static::hasDataValue($this->data, (string)$arg) || !ValidateUtils::isRequired(static::getDataValue($this->data, (string)$arg))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    protected function shouldValidateRule(string $rule, bool $hasRequired, mixed $value, bool $nullable): bool
    {
        if ($rule === 'nullable') {
            return true;
        }

        if (in_array($rule, ['required', 'requiredIf', 'requiredWith', 'requiredWithout', 'present', 'filled'], true)) {
            return true;
        }

        if ($nullable && !ValidateUtils::isRequired($value)) {
            return false;
        }

        return $hasRequired || ValidateUtils::isRequired($value);
    }

    /**
     * @param Rule $rule
     * @param string $field
     * @return string
     */
    protected function getValidateMessage(Rule $rule, string $field): string
    {
        $message = $this->messages[$field . '.' . $rule->getName()] ?? ($this->validateMessages[$rule->getName()] ?? $this->validateMessages['default_message']);
        $args = $rule->getArgs() instanceof Closure ? [] : $rule->getArgs();
        $vars = [
            ...$args,
            'field' => $field,
            'rule' => $rule->format(),
            'attribute' => $this->attributes[$field] ?? $field,
        ];
        return Str::template($this->trans($message), $vars, ['open' => ':', 'close' => '']);
    }

    /**
     * @param string $message
     * @return string
     */
    protected function trans(string $message): string
    {
        if (isset($this->translator)) {
            $messages = [$message, 'validator.' . $message];
            foreach ($messages as $item) {
                if ($this->translator->has($item)) {
                    return $this->translator->trans($item);
                }
            }
        }
        return $message;
    }

    /**
     * @param string $rule
     * @param callable $handler
     * @param string|null $message
     * @return self
     */
    public function extend(string $rule, callable $handler, ?string $message = null): self
    {
        $this->validateHandlers[$rule] = $handler;
        if ($message) {
            $this->validateMessages[$rule] = $message;
        }
        return $this;
    }

    /**
     * @param string|array $rule
     * @param string $message
     * @return self
     */
    public function validateMessage(string|array $rule, string $message = ''): self
    {
        if (is_array($rule)) {
            $this->validateMessages = array_merge($this->validateMessages, $rule);
        } else {
            $this->validateMessages[$rule] = $message;
        }
        return $this;
    }

    /**
     * @param array $data
     * @return self
     */
    public function data(array $data): self
    {
        $this->data = $data;
        return $this;
    }

    /**
     * @param string|array $field
     * @param string|array $rule
     * @return self
     */
    public function rule(string|array $field, string|array $rule = []): self
    {
        return $this->setRule('rules', $field, $rule);
    }

    /**
     * @param string $property
     * @param string|array $field
     * @param string|array $rule
     * @return self
     */
    protected function setRule(string $property, string|array $field, string|array $rule = []): self
    {
        if (is_array($field)) {
            foreach ($field as $key => $val) {
                $this->setRule($property, $key, $val);
            }
        } else {
            $this->{$property}[$field] = new RuleSet($rule);
        }
        return $this;
    }

    /**
     * @param array $attributes
     * @return self
     */
    public function attribute(array $attributes): self
    {
        $this->attributes = array_merge($this->attributes, $attributes);
        return $this;
    }

    /**
     * @param array $messages
     * @return self
     */
    public function message(array $messages): self
    {
        $this->messages = array_merge($this->messages, $messages);
        return $this;
    }

    /**
     * @param array $only
     * @return self
     */
    public function only(array $only): self
    {
        $this->only = $only;
        return $this;
    }

    /**
     * @param array $except
     * @return self
     */
    public function except(array $except): self
    {
        $this->except = $except;
        return $this;
    }

    /**
     * @param string|array $field
     * @param string|array $rule
     * @return self
     */
    public function append(string|array $field, string|array $rule = []): self
    {
        return $this->setRule('append', $field, $rule);
    }

    /**
     * @param string|array $field
     * @param string|array $rule
     * @return self
     */
    public function remove(string|array $field, string|array $rule = []): self
    {
        if (is_array($field)) {
            foreach ($field as $key => $value) {
                $this->remove($key, $value);
            }
        } else {
            $this->remove[$field] = is_string($rule) ? explode('|', $rule) : $rule;
        }
        return $this;
    }

    /**
     * 设置错误是否抛出异常
     * @param bool $failException
     * @return self
     */
    public function failException(bool $failException): self
    {
        $this->failException = $failException;
        return $this;
    }

    /**
     * @param string $scene
     * @return self
     */
    public function scene(string $scene): self
    {
        $this->currentScene = $scene;
        return $this;
    }

    /**
     * @param array $scenes
     * @return self
     */
    public function scenes(array $scenes): self
    {
        $this->scenes = array_merge($this->scenes, $scenes);
        return $this;
    }

    /**
     * @param string $scene
     * @return bool
     */
    public function hasScene(string $scene): bool
    {
        return isset($this->scenes[$scene]) || method_exists($this, 'scene' . Str::studly($scene));
    }

    /**
     * @param string $scene
     * @return Closure
     */
    public function getScene(string $scene): Closure
    {
        return function () use ($scene) {
            $item = $this->scenes[$scene] ?? null;
            if ($item !== null) {
                if ($item instanceof Closure) {
                    $item($this);
                } else if (is_array($item)) {
                    $this->only = $item;
                }
            } else {
                call_user_func([$this, 'scene' . Str::studly($scene)]);
            }
        };
    }

    /**
     * 判断字段规则是否存在
     * @param string $field
     * @param string|array $rules
     * @return bool
     */
    public function hasRule(string $field, string|array $rules): bool
    {
        return isset($this->rules[$field]) && $this->rules[$field]->has($rules);
    }

    /**
     * 设置是否批量验证
     * @param bool $batch
     * @return self
     */
    public function batch(bool $batch): self
    {
        $this->batch = $batch;
        return $this;
    }

    /**
     * @return array
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * 获取数据集合
     * @param array $data
     * @param string $key
     * @return array
     */
    public static function getDataSet(array $data, $key): array
    {
        if (is_string($key) && str_contains($key, '*')) {
            if (substr_count($key, '*') > 1) {
                [$key1, $key2] = explode('.*.', $key, 2);

                $array = static::getDataValue($data, $key1);
                $items = is_array($array) ? static::getDataSet($data, $key1 . '.*') : [];
                $values = [];
                foreach ($items as $item) {
                    if (is_array($item)) {
                        $values = array_merge($values, static::getDataSet($item, $key2));
                    }
                }
                return $values;
            }

            if (str_ends_with($key, '*')) {
                [$key] = explode('.*', $key);
                $value = static::getDataValue($data, $key) ?: [];
                return is_array($value) ? $value : [$value];
            }
            [$key, $column] = explode('.*.', $key);

            $value = static::getDataValue($data, $key);
            if (!is_array($value)) {
                $value = [];
            }

            return array_map(function ($item) use ($column) {
                return $item[$column] ?? null;
            }, $value);
        }

        $value = static::getDataValue($data, $key);
        return is_null($value) ? [] : [$value];
    }

    /**
     * 获取数据值
     * @param array $data
     * @param string $field
     * @return mixed
     */
    protected static function getDataValue(array $data, string $field): mixed
    {
        return Arr::get($data, $field);
    }

    protected static function hasDataValue(array $data, string $field): bool
    {
        return Arr::has($data, $field);
    }
}
