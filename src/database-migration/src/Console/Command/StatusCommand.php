<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use Symfony\Component\Console\Input\InputOption;

use function is_string;

class StatusCommand extends AbstractCommand
{
    protected string $name = 'migrate:status';

    protected string $description = 'Show migration status';

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [
            ...parent::getOptions(),
            ['format', 'f', InputOption::VALUE_REQUIRED, 'The output format: text or json. Defaults to text.'],
        ];
    }

    public function handle(): void
    {
        $format = $this->input->getOption('format');
        $format = is_string($format) && $format !== '' ? $format : null;

        // Keep stdout machine-readable when JSON output is requested.
        $infoOutput = $format === self::FORMAT_JSON ? $this->output->getErrorStyle() : $this->output;

        $connection = $this->connectionName();
        if (! $this->writeEnvironmentOutput($connection, $infoOutput)) {
            $this->exitCode = self::CODE_ERROR;

            return;
        }

        if ($format !== null) {
            $infoOutput->writeln('<info>using format</info> ' . $format, $this->verbosityLevel);
        }

        $infoOutput->writeln('<info>ordering by</info> ' . $this->config()->getVersionOrder() . ' time', $this->verbosityLevel);

        $result = $this->manager()->printStatus($connection, $format);

        if ($result['hasMissingMigration']) {
            $this->exitCode = self::CODE_STATUS_MISSING;
        } elseif ($result['hasDownMigration']) {
            $this->exitCode = self::CODE_STATUS_DOWN;
        }
    }
}
