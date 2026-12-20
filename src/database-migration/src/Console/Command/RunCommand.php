<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use DateTime;
use Exception;
use Symfony\Component\Console\Input\InputOption;

use function microtime;
use function sprintf;

class RunCommand extends AbstractCommand
{
    protected string $name = 'migrate:run';

    protected string $description = 'Run the database migrations';

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [
            ...parent::getOptions(),
            ['target', 't', InputOption::VALUE_REQUIRED, 'The version number to migrate to'],
            ['date', 'd', InputOption::VALUE_REQUIRED, 'The date to migrate to'],
            ['count', 'k', InputOption::VALUE_REQUIRED, 'The number of migrations to run'],
            ['dry-run', 'x', InputOption::VALUE_NONE, 'Dump query to standard output instead of executing it'],
            ['fake', null, InputOption::VALUE_NONE, "Mark any migrations selected as run, but don't actually execute them"],
        ];
    }

    /**
     * @throws Exception
     */
    public function handle(): void
    {
        $connection = $this->connectionName();
        if (! $this->writeInformationOutput($connection)) {
            $this->exitCode = self::CODE_ERROR;

            return;
        }

        $manager = $this->manager();
        $versionOrder = $this->config()->getVersionOrder();
        $this->output->writeln('<info>ordering by</info> ' . $versionOrder . ' time', $this->verbosityLevel);

        $fake = (bool) $this->input->getOption('fake');
        if ($fake) {
            $this->output->writeln('<comment>warning</comment> performing fake migrations', $this->verbosityLevel);
        }

        $target = $this->input->getOption('target');
        $version = $target !== null ? (int) $target : null;
        $date = $this->input->getOption('date');
        $count = $this->input->getOption('count') !== null ? (int) $this->input->getOption('count') : null;

        $start = microtime(true);
        if ($count !== null) {
            $manager->migrateToCount($connection, $count, $fake);
        } elseif ($date !== null) {
            $manager->migrateToDateTime($connection, new DateTime((string) $date), $fake);
        } else {
            $manager->migrate($connection, $version, $fake);
        }
        $end = microtime(true);

        $this->output->writeln('', $this->verbosityLevel);
        $this->output->writeln('<comment>All Done. Took ' . sprintf('%.4fs', $end - $start) . '</comment>', $this->verbosityLevel);
    }
}
