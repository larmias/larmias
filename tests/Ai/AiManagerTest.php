<?php

declare(strict_types=1);

namespace LarmiasTest\Ai;

use Larmias\Ai\AiManager;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\ProviderFactory;
use Larmias\Config\Config;
use Larmias\Di\Container;
use LarmiasTest\Ai\Assistant\Support\MockProvider;
use LarmiasTest\Ai\Assistant\Tools\ClockTool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class AiManagerTest extends TestCase
{
    public function testDefaultProviderIsIsolated(): void
    {
        $manager = $this->manager();

        $this->assertNotSame($manager->provider(), $manager->provider());
    }

    public function testInterleavedStreamsReturnTheirOwnResponses(): void
    {
        $manager = $this->manager();
        $streams = [$manager->stream('alpha', 'mock'), $manager->stream('bravo', 'mock')];
        $content = ['', ''];
        do {
            $running = false;
            foreach ($streams as $i => $stream) {
                if ($stream->valid()) {
                    $running = true;
                    $content[$i] .= $stream->current()->content;
                    $stream->next();
                }
            }
        } while ($running);
        foreach (['alpha', 'bravo'] as $i => $prompt) {
            self::assertStringContainsString($prompt, $content[$i]);
            self::assertSame($content[$i], $streams[$i]->getReturn()->message()->getContent());
        }
        $first = $manager->provider();
        $first->systemPrompt('private')->setTools([new ClockTool()]);
        $second = $manager->provider();
        self::assertNull((new ReflectionProperty($second, 'system'))->getValue($second));
        self::assertSame([], (new ReflectionProperty($second, 'tools'))->getValue($second));
    }

    public function testNamedProviderIsSeparate(): void
    {
        $manager = $this->manager();

        $this->assertNotSame($manager->provider('deepseek'), $manager->provider('ollama'));
    }

    public function testGetConfig(): void
    {
        $manager = $this->manager();

        $this->assertSame('deepseek', $manager->getConfig('default'));
        $this->assertSame('deepseek-chat', $manager->getConfig('providers.deepseek.model'));
        $this->assertSame('fallback', $manager->getConfig('missing', 'fallback'));
    }

    public function testUndefinedProviderThrows(): void
    {
        $this->expectException(AiException::class);

        $this->manager()->provider('not-configured');
    }

    protected function manager(): AiManager
    {
        $config = new Config([
            'ai' => [
                'default' => 'deepseek',
                'providers' => [
                    'mock' => ['driver' => MockProvider::class],
                    'deepseek' => [
                        'driver' => 'deepseek',
                        'key' => 'sk-test',
                        'model' => 'deepseek-chat',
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
        $factory = new ProviderFactory($config, new HttpClientFactory($container, $config));

        return new AiManager($config, $factory);
    }
}
