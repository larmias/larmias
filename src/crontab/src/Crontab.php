<?php

declare(strict_types=1);

namespace Larmias\Crontab;

use Closure;
use InvalidArgumentException;
use JsonSerializable;
use Opis\Closure as Opis;
use UnexpectedValueException;

use function array_key_exists;
use function base64_decode;
use function is_array;
use function is_string;

/**
 * @phpstan-consistent-constructor
 */
class Crontab implements JsonSerializable
{
    protected bool $singleton = false;

    protected bool $onOneServer = false;

    protected ?string $mutexName = null;

    protected int $mutexExpires = 3600;

    protected int $executeTime = 0;

    protected bool $enable = true;

    public function __construct(protected string $rule = '', protected mixed $handler = null, protected string $name = '')
    {
        if ($this->name === '') {
            $this->name = static::class;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function parse(array $data): Crontab
    {
        $name = $data['name'] ?? null;
        $rule = $data['rule'] ?? null;
        if (! is_string($name) || $name === '') {
            throw new UnexpectedValueException('Crontab name is required');
        }
        if (! is_string($rule) || $rule === '') {
            throw new UnexpectedValueException('Crontab rule is required');
        }
        if (! array_key_exists('handler', $data)) {
            throw new UnexpectedValueException('Crontab handler is required');
        }

        $crontab = new static($rule, null, $name);
        $handler = $data['handler'];
        if (is_array($handler) && isset($handler['type'])) {
            if ($handler['type'] === 'closure') {
                if (! isset($handler['handler']) || ! is_string($handler['handler'])) {
                    throw new UnexpectedValueException('Invalid serialized closure format');
                }
                $version = (int) ($handler['version'] ?? 3);
                if ($version === 3) {
                    $handler = Opis\v3_unserialize($handler['handler']);
                } elseif ($version === 4 && ($bytes = base64_decode($handler['handler'], true)) !== false) {
                    $handler = Opis\unserialize($bytes);
                } else {
                    throw new UnexpectedValueException('Invalid serialized closure format');
                }
                if (! $handler instanceof Closure) {
                    throw new UnexpectedValueException('Expected a closure handler');
                }
            } else {
                if (! array_key_exists('handler', $handler)) {
                    throw new UnexpectedValueException('Invalid serialized handler format');
                }
                $handler = $handler['handler'];
            }
        }

        $crontab->setHandler($handler);
        $crontab->setExecuteTime((int) ($data['executeTime'] ?? 0));
        $crontab->setEnable((bool) ($data['enable'] ?? true));
        $mutexExpires = (int) ($data['mutexExpires'] ?? 3600);
        $crontab->setMutexExpires($mutexExpires > 0 ? $mutexExpires : 3600);
        if (isset($data['mutexName']) && is_string($data['mutexName']) && $data['mutexName'] !== '') {
            $crontab->setMutexName($data['mutexName']);
        }
        $crontab->setOnOneServer((bool) ($data['onOneServer'] ?? false));
        $crontab->setSingleton((bool) ($data['singleton'] ?? false));
        return $crontab;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        if ($this->mutexName !== null && $this->mutexName === 'mutex:' . $this->name) {
            $this->mutexName = null;
        }
        $this->name = $name;
        return $this;
    }

    public function getRule(): string
    {
        return $this->rule;
    }

    public function setRule(string $rule): self
    {
        $this->rule = $rule;
        return $this;
    }

    public function getHandler(): mixed
    {
        return $this->handler;
    }

    public function setHandler(mixed $handler): self
    {
        $this->handler = $handler;
        return $this;
    }

    public function isSingleton(): bool
    {
        return $this->singleton;
    }

    public function setSingleton(bool $singleton): self
    {
        $this->singleton = $singleton;
        return $this;
    }

    public function isOnOneServer(): bool
    {
        return $this->onOneServer;
    }

    public function setOnOneServer(bool $onOneServer): self
    {
        $this->onOneServer = $onOneServer;
        return $this;
    }

    public function getMutexName(): string
    {
        return $this->mutexName ?? 'mutex:' . $this->name;
    }

    public function setMutexName(string $mutexName): self
    {
        $this->mutexName = $mutexName;
        return $this;
    }

    public function getMutexExpires(): int
    {
        return $this->mutexExpires;
    }

    public function setMutexExpires(int $mutexExpires): self
    {
        if ($mutexExpires <= 0) {
            throw new InvalidArgumentException('mutexExpires must be greater than 0');
        }
        $this->mutexExpires = $mutexExpires;
        return $this;
    }

    public function getExecuteTime(): int
    {
        return $this->executeTime;
    }

    public function setExecuteTime(int $executeTime): self
    {
        $this->executeTime = $executeTime;
        return $this;
    }

    public function isEnable(): bool
    {
        return $this->enable;
    }

    public function setEnable(bool $enable): self
    {
        $this->enable = $enable;
        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $handler = ['type' => 'mixed', 'handler' => $this->getHandler()];
        if ($handler['handler'] instanceof Closure) {
            $handler['type'] = 'closure';
            $handler['version'] = 4;
            $handler['handler'] = base64_encode(Opis\serialize($handler['handler']));
        }
        return [
            'name' => $this->getName(),
            'rule' => $this->getRule(),
            'handler' => $handler,
            'mutexName' => $this->getMutexName(),
            'mutexExpires' => $this->getMutexExpires(),
            'executeTime' => $this->getExecuteTime(),
            'enable' => $this->isEnable(),
            'singleton' => $this->isSingleton(),
            'onOneServer' => $this->isOnOneServer(),
        ];
    }
}
