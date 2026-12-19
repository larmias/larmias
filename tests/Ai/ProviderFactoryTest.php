<?php

declare(strict_types=1);

namespace LarmiasTest\Ai;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\ProviderFactory;
use Larmias\Config\Config;
use Larmias\Di\Container;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Providers\Deepseek\Deepseek;
use NeuronAI\Providers\Ollama\Ollama;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Providers\OpenAILike;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class ProviderFactoryTest extends TestCase
{
    public function testMakeFromConfig(): void
    {
        $provider = $this->factory()->make('deepseek');

        $this->assertInstanceOf(Deepseek::class, $provider);
        $this->assertSame('deepseek-chat', $provider->getModel());
    }

    public function testHttpClientIsInjected(): void
    {
        $provider = $this->factory()->make('openai');

        $this->assertInstanceOf(OpenAI::class, $provider);
        $this->assertInstanceOf(HttpClientInterface::class, $provider->getHttpClient());
    }

    public function testOllamaUsesUrlKey(): void
    {
        $provider = $this->factory()->make('ollama');

        $this->assertInstanceOf(Ollama::class, $provider);
        $this->assertSame('qwen2.5', $provider->getModel());
    }

    public function testCamelCaseParameterMatchesSnakeCaseConfig(): void
    {
        $provider = $this->factory()->make('local', [
            'driver' => OpenAILike::class,
            'base_uri' => 'http://127.0.0.1:8000/v1',
            'key' => 'local',
            'model' => 'local-model',
        ]);

        $this->assertInstanceOf(OpenAILike::class, $provider);
        $this->assertSame('local-model', $provider->getModel());
    }

    public function testMissingRequiredConfigThrows(): void
    {
        $this->expectException(AiException::class);

        $this->factory()->make('broken', [
            'driver' => 'openai',
            'model' => 'gpt-4o-mini',
        ]);
    }

    public function testUnknownDriverThrows(): void
    {
        $this->expectException(AiException::class);

        $this->factory()->resolveDriver('not-a-driver');
    }

    public function testResolveDriverAlias(): void
    {
        $this->assertSame(Deepseek::class, $this->factory()->resolveDriver('deepseek'));
        $this->assertSame(OpenAILike::class, $this->factory()->resolveDriver(OpenAILike::class));
    }

    public function testUndefinedProviderThrows(): void
    {
        $this->expectException(AiException::class);

        $this->factory()->make('not-configured');
    }

    public function testReflectionMetadataIsCachedWhileInstancesStayIsolated(): void
    {
        $factory = $this->factory();
        $first = $factory->make('deepseek');
        $second = $factory->make('deepseek');

        $this->assertInstanceOf(Deepseek::class, $first);
        $this->assertNotSame($first, $second);
        $this->assertSame('deepseek-chat', $second->getModel());

        $metadata = (new ReflectionProperty($factory, 'metadata'))->getValue($factory);
        $this->assertArrayHasKey(Deepseek::class, $metadata);
    }

    protected function factory(): ProviderFactory
    {
        $config = new Config([
            'ai' => [
                'default' => 'deepseek',
                'providers' => [
                    'deepseek' => [
                        'driver' => 'deepseek',
                        'key' => 'sk-test',
                        'model' => 'deepseek-chat',
                    ],
                    'openai' => [
                        'driver' => 'openai',
                        'key' => 'sk-test',
                        'model' => 'gpt-4o-mini',
                    ],
                    'ollama' => [
                        'driver' => 'ollama',
                        'url' => 'http://127.0.0.1:11434/api',
                        'model' => 'qwen2.5',
                    ],
                ],
                'http' => ['client' => 'curl'],
            ],
        ]);

        $container = Container::getInstance();

        return new ProviderFactory($config, new HttpClientFactory($container, $config));
    }
}
