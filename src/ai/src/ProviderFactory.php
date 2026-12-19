<?php

declare(strict_types=1);

namespace Larmias\Ai;

use Larmias\Ai\Contracts\ProviderFactoryInterface;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Contracts\ConfigInterface;
use NeuronAI\HttpClient\HttpClientInterface;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\Alibaba\DashScopeOpenAI;
use NeuronAI\Providers\Anthropic\Anthropic;
use NeuronAI\Providers\Cohere\Cohere;
use NeuronAI\Providers\Deepseek\Deepseek;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\HuggingFace\HuggingFace;
use NeuronAI\Providers\Mistral\Mistral;
use NeuronAI\Providers\Ollama\Ollama;
use NeuronAI\Providers\OpenAI\OpenAI;
use NeuronAI\Providers\OpenAI\Responses\OpenAIResponses;
use NeuronAI\Providers\XAI\Grok;
use NeuronAI\Providers\ZAI\ZAI;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

use function class_exists;
use function is_a;
use function sprintf;
use function str_replace;
use function strtolower;

/**
 * 依据配置构造 neuron 提供者，并把框架的 HTTP 客户端注入进去。
 *
 * 构造参数按名称匹配配置键，因此支持任意 neuron 提供者而无需逐个适配。
 */
class ProviderFactory implements ProviderFactoryInterface
{
    /**
     * 驱动别名.
     * @var array<string, class-string<AIProviderInterface>>
     */
    public const DRIVERS = [
        'openai' => OpenAI::class,
        'openai-responses' => OpenAIResponses::class,
        'deepseek' => Deepseek::class,
        'anthropic' => Anthropic::class,
        'gemini' => Gemini::class,
        'ollama' => Ollama::class,
        'mistral' => Mistral::class,
        'cohere' => Cohere::class,
        'huggingface' => HuggingFace::class,
        'zai' => ZAI::class,
        'xai' => Grok::class,
        'grok' => Grok::class,
        'dashscope' => DashScopeOpenAI::class,
    ];

    /**
     * 驱动类 => 反射构造元数据；Provider 实例仍每次新建，避免可变状态串用.
     *
     * @var array<string, array{reflection: ReflectionClass<object>, constructor: null|array<int, array{name: string, http: bool, has_default: bool, allows_null: bool}>}>
     */
    protected array $metadata = [];

    public function __construct(protected ConfigInterface $config, protected HttpClientFactory $httpClientFactory)
    {
    }

    /**
     * @param array<string, mixed> $config
     * @throws AiException
     */
    public function make(string $name, array $config = []): AIProviderInterface
    {
        if ($config === []) {
            $config = (array) $this->config->get('ai.providers.' . $name, []);
        }

        if ($config === []) {
            throw new AiException(sprintf('AI provider config [%s] is not defined.', $name));
        }

        return $this->build($name, $config);
    }

    public function resolveDriver(string $driver): string
    {
        if (isset(self::DRIVERS[$driver])) {
            return self::DRIVERS[$driver];
        }

        if (class_exists($driver)) {
            return $driver;
        }

        throw new AiException(sprintf('Unsupported AI provider driver [%s].', $driver));
    }

    /**
     * @param array<string, mixed> $config
     */
    protected function build(string $name, array $config): AIProviderInterface
    {
        $driver = (string) ($config['driver'] ?? $name);
        $class = $this->resolveDriver($driver);

        if (! is_a($class, AIProviderInterface::class, true)) {
            throw new AiException(sprintf('AI provider [%s] must implement %s.', $class, AIProviderInterface::class));
        }

        $metadata = $this->metadata($class);

        if ($metadata['constructor'] === null) {
            return $metadata['reflection']->newInstance();
        }

        $args = [];

        foreach ($metadata['constructor'] as $parameter) {
            $parameterName = $parameter['name'];

            if ($parameter['http']) {
                $args[$parameterName] = $this->httpClientFactory->make();
                continue;
            }

            $key = $this->findConfigKey($config, $parameterName);

            if ($key !== null) {
                $args[$parameterName] = $config[$key];
                continue;
            }

            if ($parameter['has_default']) {
                continue;
            }

            if ($parameter['allows_null']) {
                $args[$parameterName] = null;
                continue;
            }

            throw new AiException(sprintf(
                'AI provider [%s] is missing the required config key "%s".',
                $name,
                $parameterName
            ));
        }

        return new $class(...$args);
    }

    /**
     * @param class-string $class
     * @return array{reflection: ReflectionClass<object>, constructor: null|array<int, array{name: string, http: bool, has_default: bool, allows_null: bool}>}
     */
    protected function metadata(string $class): array
    {
        if (isset($this->metadata[$class])) {
            return $this->metadata[$class];
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $parameters = null;

        if ($constructor !== null) {
            $parameters = [];

            foreach ($constructor->getParameters() as $parameter) {
                $parameters[] = [
                    'name' => $parameter->getName(),
                    'http' => $this->isHttpClient($parameter),
                    'has_default' => $parameter->isDefaultValueAvailable(),
                    'allows_null' => $parameter->allowsNull(),
                ];
            }
        }

        return $this->metadata[$class] = [
            'reflection' => $reflection,
            'constructor' => $parameters,
        ];
    }

    /**
     * 判断构造参数是否为 HTTP 客户端.
     */
    protected function isHttpClient(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return false;
        }

        return is_a($type->getName(), HttpClientInterface::class, true);
    }

    /**
     * 配置键与参数名统一为小写去下划线后比较，兼容 base_uri/baseUri 两种写法.
     * @param array<string, mixed> $config
     */
    protected function findConfigKey(array $config, string $parameterName): ?string
    {
        $normalized = $this->normalize($parameterName);

        foreach ($config as $key => $value) {
            if ($this->normalize((string) $key) === $normalized) {
                return (string) $key;
            }
        }

        return null;
    }

    protected function normalize(string $name): string
    {
        return strtolower(str_replace('_', '', $name));
    }
}
