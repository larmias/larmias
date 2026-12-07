<?php

declare(strict_types=1);

namespace Larmias\Validation\Middleware;

use FastRoute\Dispatcher;
use Larmias\Contracts\ContainerInterface;
use Larmias\Di\Annotation\Inject;
use Larmias\Di\AnnotationCollector;
use Larmias\HttpServer\Exceptions\HttpException;
use Larmias\HttpServer\Message\Request;
use Larmias\Routing\Dispatched;
use Larmias\Support\Helper;
use Larmias\Support\Reflection\ReflectionManager;
use Larmias\Support\Reflection\ReflectUtil;
use Larmias\Validation\Annotation\Scene;
use Larmias\Validation\Annotation\Validate;
use Larmias\Validation\Contracts\ValidatesWhenResolved;
use Larmias\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Closure;
use Throwable;
use function Larmias\Support\make;

class ValidationMiddleware implements MiddlewareInterface
{
    #[Inject]
    protected Request $request;

    public function __construct(protected ContainerInterface $container)
    {
    }

    /**
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     * @throws Throwable
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        /** @var Dispatched $dispatched */
        $dispatched = $request->getAttribute(Dispatched::class);

        if (!$dispatched instanceof Dispatched) {
            throw new HttpException(sprintf('The dispatched object is not a %s object.', Dispatched::class));
        }

        if (!$this->shouldHandle($dispatched)) {
            return $handler->handle($request);
        }

        $prepareHandler = Helper::prepareHandler($dispatched->rule->getHandler());
        if (!$prepareHandler) {
            return $handler->handle($request);
        }

        [$requestHandler, $method] = $prepareHandler;
        /** @var Validate[] $validateList */
        $validateList = AnnotationCollector::get(sprintf('%s.method.%s.%s', $requestHandler, $method, Validate::class));
        if ($validateList) {
            foreach ($validateList as $validate) {
                $instance = make($validate->validate, [], true);
                if ($instance instanceof Validator) {
                    if ($validate->scene) {
                        $instance->scene($validate->scene);
                    }
                    $instance->data($this->request->all())
                        ->batch($validate->batch)
                        ->failException(true)
                        ->fails();
                }
            }
        }

        $reflectionMethod = ReflectionManager::reflectMethod($requestHandler, $method);
        $parameters = $reflectionMethod->getParameters();
        foreach ($parameters as $parameter) {
            if ($parameter->getType() === null) {
                continue;
            }
            $className = $parameter->getType()->getName();
            if ($this->isImplementedValidatesWhenResolved($className)) {
                /** @var ValidatesWhenResolved $formRequest */
                $formRequest = $this->container->get($className);
                if (method_exists($formRequest, 'setContainer')) {
                    $formRequest->setContainer($this->container);
                }
                if (method_exists($formRequest, 'scene')) {
                    $scene = $this->getScene($requestHandler, $method);
                    $formRequest->scene($scene);
                }
                $formRequest->validateResolved();
            }
        }
        return $handler->handle($request);
    }

    protected function getScene(string $className, string $method): string
    {
        $scene = AnnotationCollector::get(sprintf('%s.method.%s.%s', $className, $method, Scene::class))[0] ?? null;
        if ($scene) {
            /** @var Scene $scene */
            return $scene->scene ?? $method;
        }

        return $method;
    }

    protected function isImplementedValidatesWhenResolved(string $className): bool
    {
        return class_exists($className) && ReflectUtil::classHasImplement($className, ValidatesWhenResolved::class);
    }

    /**
     * @param Dispatched $dispatched
     * @return bool
     */
    protected function shouldHandle(Dispatched $dispatched): bool
    {
        return $dispatched->status === Dispatcher::FOUND && !$dispatched->rule->getHandler() instanceof Closure;
    }
}