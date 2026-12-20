<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use Symfony\Component\Console\Input\InputOption;

use function is_array;
use function microtime;
use function sprintf;
use function trim;

class SeedRunCommand extends AbstractCommand
{
    protected string $name = 'seed:run';

    protected string $description = 'Run database seeders';

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [
            ...parent::getOptions(),
            ['seed', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'What is the name of the seeder?'],
            ['dry-run', 'x', InputOption::VALUE_NONE, 'Dump query to standard output instead of executing it'],
        ];
    }

    public function handle(): void
    {
        $connection = $this->connectionName();
        if (! $this->writeInformationOutput($connection)) {
            $this->exitCode = self::CODE_ERROR;

            return;
        }

        $manager = $this->manager();
        $seedSet = $this->input->getOption('seed');
        $seedSet = is_array($seedSet) ? $seedSet : [];

        $start = microtime(true);

        if (empty($seedSet)) {
            // run all the seed(ers)
            $manager->seed($connection);
        } else {
            // run seed(ers) specified in a list
            foreach ($seedSet as $seed) {
                $manager->seed($connection, trim((string) $seed));
            }
        }

        $end = microtime(true);

        $this->output->writeln('', $this->verbosityLevel);
        $this->output->writeln('<comment>All Done. Took ' . sprintf('%.4fs', $end - $start) . '</comment>', $this->verbosityLevel);
    }
}
