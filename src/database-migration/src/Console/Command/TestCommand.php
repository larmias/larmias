<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use InvalidArgumentException;
use Larmias\Database\Migration\Migration\Manager\Environment;

use function is_string;
use function sprintf;

class TestCommand extends AbstractCommand
{
    protected string $name = 'migrate:test';

    protected string $description = 'Verify the migration configuration and database connectivity';

    public function handle(): void
    {
        $config = $this->config();

        // Verify the configured migration and seed directories exist and are writable
        foreach ($config->getMigrationPaths() as $path) {
            if (is_string($path) && $path !== '') {
                $this->verifyMigrationDirectory($path);
            }
        }
        foreach ($config->getSeedPaths() as $path) {
            if (is_string($path) && $path !== '') {
                $this->verifySeedDirectory($path);
            }
        }

        $connectionName = $this->connectionName();
        if (! $config->hasEnvironment($connectionName)) {
            throw new InvalidArgumentException(sprintf('The connection "%s" does not exist', $connectionName));
        }

        $this->output->writeln(sprintf('<info>validating connection</info> %s', $connectionName), $this->verbosityLevel);
        $environment = new Environment($connectionName, (array) $config->getEnvironment($connectionName));
        $environment->setInput($this->input);
        $environment->setOutput($this->output);

        $adapter = $environment->getAdapter();
        $adapter->connect();
        $adapter->query('SELECT 1');

        $this->output->writeln('<info>success!</info>', $this->verbosityLevel);
    }
}
