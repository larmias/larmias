<?php

declare(strict_types=1);

namespace LarmiasTest\Validation;

use Closure;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Validator\ValidatorException;
use Larmias\Contracts\Validator\ValidatorFactoryInterface;
use Larmias\Contracts\ValidatorInterface;
use Larmias\Http\Message\ServerRequest;
use Larmias\Validation\Request\FormRequest;
use Larmias\Validation\ValidatorFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FormRequestTest extends TestCase
{
    public function testSceneIsStoredInContext(): void
    {
        $request = $this->makeRequest();

        self::assertSame($request, $request->scene('create'));
        self::assertSame('create', $request->getScene());
    }

    public function testValidatedUsesFactoryRulesMessagesAttributesAndScene(): void
    {
        $request = $this->makeRequest(
            serverRequest: $this->makeServerRequest(['name' => 'John', 'password' => '123'])
        );

        $request->scene('profile');

        self::assertSame(['name' => 'John'], $request->validated());
    }

    public function testValidateResolvedThrowsWhenValidationFails(): void
    {
        $request = $this->makeRequest(
            serverRequest: $this->makeServerRequest(['name' => '', 'password' => '123'])
        );

        $this->expectException(ValidatorException::class);

        $request->validateResolved();
    }

    public function testCustomValidatorMethodIsUsed(): void
    {
        $request = $this->makeCustomRequest(
            serverRequest: $this->makeServerRequest(['token' => 'ok'])
        );

        self::assertSame(['token' => 'ok'], $request->validated());
    }

    private function makeRequest(?ServerRequestInterface $serverRequest = null): TestFormRequest
    {
        $context = new ArrayContext();
        $context->set(ServerRequestInterface::class, $serverRequest ?? $this->makeServerRequest());
        $request = new TestFormRequest($context);
        $request->setContainer(new ValidationTestContainer([
            ValidatorFactoryInterface::class => new ValidatorFactory(),
        ]));
        return $request;
    }

    private function makeCustomRequest(?ServerRequestInterface $serverRequest = null): CustomValidatorFormRequest
    {
        $context = new ArrayContext();
        $context->set(ServerRequestInterface::class, $serverRequest ?? $this->makeServerRequest());
        $request = new CustomValidatorFormRequest($context);
        $request->setContainer(new ValidationTestContainer([
            ValidatorFactoryInterface::class => new ValidatorFactory(),
        ]));
        return $request;
    }

    private function makeServerRequest(array $post = [], array $query = [], array $files = []): ServerRequestInterface
    {
        return ServerRequest::create([
            'method' => 'POST',
            'uri' => 'http://localhost/users',
            'header' => [],
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'query' => $query,
            'post' => $post,
            'file' => $files,
        ]);
    }
}

class TestFormRequest extends FormRequest
{
    public function getRules(): array
    {
        return [
            'name' => 'required|string',
            'password' => 'required|string|min:8',
        ];
    }

    public function getMessages(): array
    {
        return [
            'name.required' => 'Name is required',
        ];
    }

    public function getScenes(): array
    {
        return [
            'profile' => ['name'],
        ];
    }

    public function getAttributes(): array
    {
        return [
            'name' => 'Name',
        ];
    }
}

class CustomValidatorFormRequest extends FormRequest
{
    public function validator(ValidatorFactoryInterface $factory, ?string $scene = null): ValidatorInterface
    {
        return $factory->make($this->validationData(), [
            'token' => 'required',
        ]);
    }
}

class ArrayContext implements ContextInterface
{
    private array $items = [];

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return $this->items[$id] ?? $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        return $this->items[$id] = $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        if (! $this->has($id)) {
            $this->set($id, $closure());
        }
        return $this->get($id);
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return array_key_exists($id, $this->items);
    }

    public function destroy(string $id, ?int $cid = null): void
    {
        unset($this->items[$id]);
    }

    public function inCoroutine(): bool
    {
        return false;
    }

    public function inFiber(): bool
    {
        return false;
    }
}

class ValidationTestContainer implements ContainerInterface
{
    public function __construct(private array $items = [])
    {
    }

    public function get(string $id): mixed
    {
        return $this->items[$id];
    }

    public function has(string $id): bool
    {
        return isset($this->items[$id]);
    }

    public function make(string $abstract, array $params = [], bool $newInstance = false): mixed
    {
        return $this->get($abstract);
    }

    public function bind(array|string $abstract, mixed $concrete = null, bool $force = true): ContainerInterface
    {
        foreach ((array) $abstract as $key => $value) {
            if (is_int($key)) {
                $this->items[$value] = $concrete;
            } else {
                $this->items[$key] = $value;
            }
        }
        return $this;
    }

    public function bindIf(array|string $abstract, mixed $concrete = null): ContainerInterface
    {
        return $this->bind($abstract, $concrete, false);
    }

    public function getAlias(string $abstract): string
    {
        return $abstract;
    }

    public function unbind(string $name): bool
    {
        unset($this->items[$name]);
        return true;
    }

    public function exists(string $abstract): bool
    {
        return $this->has($abstract);
    }

    public function invoke(mixed $callable, array $params = [], bool $accessible = false): mixed
    {
        return $callable(...$params);
    }

    public function resolving(Closure|string $abstract, ?Closure $callback = null, int $priority = 999): void
    {
    }
}
