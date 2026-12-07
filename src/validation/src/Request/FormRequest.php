<?php

declare(strict_types=1);

namespace Larmias\Validation\Request;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Validator\ValidatorFactoryInterface;
use Larmias\Contracts\ValidatorInterface;
use Larmias\HttpServer\Message\Request;
use Larmias\Contracts\Validator\ValidatorException;
use Larmias\Validation\Contracts\ValidatesWhenResolved;

abstract class FormRequest extends Request implements ValidatesWhenResolved
{
    protected ContainerInterface $container;

    protected bool $batch = false;

    public function validateResolved(): void
    {
        $validator = $this->getValidatorInstance();
        if ($validator->fails()) {
            $this->failedValidation($validator);
        }
    }

    public function validated(): array
    {
        return $this->getValidatorInstance()->validated();
    }

    public function scene(string $scene): static
    {
        $this->context->set($this->getContextValidatorKey('scene'), $scene);
        return $this;
    }

    public function getScene(): ?string
    {
        return $this->context->get($this->getContextValidatorKey('scene'));
    }

    /**
     * 获取验证规则
     * @return array
     */
    public function getRules(): array
    {
        return [];
    }

    /**
     * 获取错误消息
     * @return array
     */
    public function getMessages(): array
    {
        return [];
    }

    /**
     * 获取验证场景
     * @return array
     */
    public function getScenes(): array
    {
        return [];
    }

    /**
     * 获取字段属性
     * @return array
     */
    public function getAttributes(): array
    {
        return [];
    }

    public function getContainer(): ContainerInterface
    {
        return $this->container;
    }

    public function setContainer(ContainerInterface $container): void
    {
        $this->container = $container;
    }

    protected function failedValidation(ValidatorInterface $validator)
    {
        throw new ValidatorException($validator);
    }

    protected function getValidatorInstance(): ValidatorInterface
    {
        return $this->context->remember($this->getContextValidatorKey(), function () {
            $factory = $this->container->get(ValidatorFactoryInterface::class);
            $scene = $this->getScene();

            if (method_exists($this, 'validator')) {
                $validator = call_user_func_array([$this, 'validator'], compact('factory', 'scene'));
            } else {
                $validator = $this->createDefaultValidator($factory, $scene);
            }

            return $validator;
        });
    }

    protected function createDefaultValidator(ValidatorFactoryInterface $factory, ?string $scene = null): ValidatorInterface
    {
        $validator = $factory->make($this->validationData(), $this->getRules(), $this->getMessages(), $this->getAttributes());

        if (method_exists($validator, 'scenes')) {
            $validator->scenes($this->getScenes());
        }

        if (method_exists($validator, 'scene') && $scene) {
            $validator->scene($scene);
        }

        if (method_exists($validator, 'batch')) {
            $validator->batch($this->batch);
        }

        return $validator;
    }

    protected function validationData(): array
    {
        return array_replace_recursive($this->all(), $this->getUploadedFiles());
    }

    protected function getContextValidatorKey(string $key = ''): string
    {
        return sprintf('%s:%s', spl_object_hash($this), $key);
    }
}
