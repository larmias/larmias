<?php

declare(strict_types=1);

namespace Larmias\Tinker\Commands;

use Larmias\Contracts\ConfigInterface;
use Larmias\Framework\Commands\Command;
use Larmias\Tinker\ClassAliasAutoloader;
use Psy\Configuration;
use Psy\Shell;
use Psy\VersionUpdater\Checker;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Throwable;
use function Larmias\Support\env;

class TinkerCommand extends Command
{
    /**
     * @var string
     */
    protected string $name = 'tinker';

    /**
     * @var string
     */
    protected string $description = 'Interact with your application';

    /**
     * @var ConfigInterface
     */
    protected ConfigInterface $config;

    /**
     * @var array
     */
    protected array $commandWhitelist = [];

    /**
     * @return void
     * @throws Throwable
     */
    public function handle(): void
    {
        $this->config = $this->container->get(ConfigInterface::class);

        $this->getApplication()->setCatchExceptions(false);

        $config = Configuration::fromInput($this->input);
        $config->setUpdateCheck(Checker::NEVER);
        $config->setUsePcntl((bool)$this->config->get('tinker.usePcntl', false));
        $config->getPresenter()->addCasters(
            $this->getCasters()
        );

        if ($this->input->getOption('execute')) {
            $config->setRawOutput(true);
        }

        $shell = new Shell($config);

        $shell->addCommands($this->getCommands());
        $shell->setIncludes($this->input->getArgument('include'));

        $shell->addCommands($this->getCommands());
        $shell->setIncludes($this->input->getArgument('include'));

        $path = env('COMPOSER_VENDOR_DIR', $this->app->getRootPath() . DIRECTORY_SEPARATOR . 'vendor');
        $path .= '/composer/autoload_classmap.php';

        $loader = ClassAliasAutoloader::register(
            $shell,
            $path,
            $this->config->get('tinker.alias', []),
            $this->config->get('tinker.dont_alias', [])
        );

        if ($code = $this->input->getOption('execute')) {
            try {
                $shell->setOutput($this->output);
                $shell->execute($code, true);
            } catch (Throwable $e) {
                $shell->writeException($e);
                return;
            } finally {
                $loader->unregister();
            }

            return;
        }

        try {
            $shell->run();
        } finally {
            $loader->unregister();
        }
    }

    /**
     * @return array
     * @throws Throwable
     */
    protected function getCommands(): array
    {
        $commands = [];

        $this->commandWhitelist = array_merge($this->commandWhitelist, (array)$this->config->get('tinker.command_white_list', []));

        foreach ($this->getApplication()->all() as $name => $command) {
            if (in_array($name, $this->commandWhitelist, true)) {
                $commands[] = $command;
            }
        }

        foreach ($this->config->get('tinker.commands', []) as $command) {
            $commands[] = $this->container->get($command);
        }

        return $commands;
    }

    /**
     * @return array
     */
    protected function getCasters(): array
    {
        $casters = [
            '\Larmias\Collection\Collection' => '\Larmias\Tinker\TinkerCaster::castCollection',
            '\Stringable' => '\Larmias\Tinker\TinkerCaster::castStringable',
            '\Symfony\Component\Console\Application' => '\Larmias\Tinker\TinkerCaster::castApplication',
        ];

        return array_merge($casters, (array)$this->config->get('tinker.casters', []));
    }

    /**
     * @return array
     */
    public function getArguments(): array
    {
        return [
            ['include', InputArgument::IS_ARRAY, 'Include file(s) before starting tinker',]
        ];
    }

    /**
     * @return array
     */
    public function getOptions(): array
    {
        return [
            ['execute', null, InputOption::VALUE_OPTIONAL, 'Execute the given code using Tinker',]
        ];
    }
}