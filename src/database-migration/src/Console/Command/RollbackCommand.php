<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use DateTime;
use InvalidArgumentException;
use Symfony\Component\Console\Input\InputOption;

use function microtime;
use function preg_match;
use function sprintf;
use function strlen;

class RollbackCommand extends AbstractCommand
{
    protected string $name = 'migrate:rollback';

    protected string $description = 'Rollback the last or to a specific migration';

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [
            ...parent::getOptions(),
            ['target', 't', InputOption::VALUE_REQUIRED, 'The version number to rollback to'],
            ['date', 'd', InputOption::VALUE_REQUIRED, 'The date to rollback to'],
            ['force', 'f', InputOption::VALUE_NONE, 'Force rollback to ignore breakpoints'],
            ['dry-run', 'x', InputOption::VALUE_NONE, 'Dump query to standard output instead of executing it'],
            ['fake', null, InputOption::VALUE_NONE, "Mark any rollbacks selected as run, but don't actually execute them"],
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
        $versionOrder = $this->config()->getVersionOrder();
        $this->output->writeln('<info>ordering by</info> ' . $versionOrder . ' time', $this->verbosityLevel);

        $fake = (bool) $this->input->getOption('fake');
        if ($fake) {
            $this->output->writeln('<comment>warning</comment> performing fake rollbacks', $this->verbosityLevel);
        }

        /** @var null|string $version */
        $version = $this->input->getOption('target');
        /** @var null|string $date */
        $date = $this->input->getOption('date');
        $force = (bool) $this->input->getOption('force');

        if ($date === null) {
            $targetMustMatchVersion = true;
            $target = $version;
        } else {
            $targetMustMatchVersion = false;
            $target = $this->getTargetFromDate($date);
        }

        $start = microtime(true);
        $manager->rollback($connection, $target, $force, $targetMustMatchVersion, $fake);
        $end = microtime(true);

        $this->output->writeln('', $this->verbosityLevel);
        $this->output->writeln('<comment>All Done. Took ' . sprintf('%.4fs', $end - $start) . '</comment>', $this->verbosityLevel);
    }

    /**
     * Get target from date.
     */
    protected function getTargetFromDate(string $date): string
    {
        if (! preg_match('/^\d{4,14}$/', $date)) {
            throw new InvalidArgumentException('Invalid date. Format is YYYY[MM[DD[HH[II[SS]]]]].');
        }

        $dateStrlenToAppend = [
            14 => '',
            12 => '00',
            10 => '0000',
            8 => '000000',
            6 => '01000000',
            4 => '0101000000',
        ];

        if (! isset($dateStrlenToAppend[strlen($date)])) {
            throw new InvalidArgumentException('Invalid date. Format is YYYY[MM[DD[HH[II[SS]]]]].');
        }

        $target = $date . $dateStrlenToAppend[strlen($date)];
        $dateTime = DateTime::createFromFormat('YmdHis', $target);

        if ($dateTime === false) {
            throw new InvalidArgumentException('Invalid date. Format is YYYY[MM[DD[HH[II[SS]]]]].');
        }

        return $dateTime->format('YmdHis');
    }
}
