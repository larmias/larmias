<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use Larmias\Database\Migration\Util\Util;
use Symfony\Component\Console\Input\InputArgument;

use function array_unique;
use function is_dir;
use function is_string;
use function rtrim;
use function sprintf;
use function str_replace;

class InitCommand extends AbstractCommand
{
    protected string $name = 'migrate:init';

    protected string $description = 'Initialize migration and seed directories';

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getArguments(): array
    {
        return [
            ['path', InputArgument::OPTIONAL, 'Optional directory to initialize instead of configured paths'],
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [];
    }

    public function handle(): void
    {
        $paths = [];
        $path = $this->input->getArgument('path');
        if (is_string($path) && $path !== '') {
            $paths[] = rtrim(str_replace('\\', '/', $path), '/');
        } else {
            $config = $this->config();
            foreach ([$config->getMigrationPaths(), $config->getSeedPaths()] as $group) {
                foreach ($group as $item) {
                    if (is_string($item) && $item !== '') {
                        $paths[] = rtrim(str_replace('\\', '/', $item), '/');
                    }
                }
            }
        }

        foreach (array_unique($paths) as $dir) {
            if (! is_dir($dir)) {
                $this->ensureDirectory($dir);
                $this->output->writeln('<info>created</info> ' . Util::relativePath($dir));
            } else {
                $this->output->writeln('<comment>exists</comment> ' . Util::relativePath($dir));
            }
        }

        $this->output->writeln(sprintf(
            '<comment>Tip:</comment> run "vendor:publish --provider=%s" to publish config/migration.php',
            'Larmias\Database\Migration\Providers\MigrationServiceProvider',
        ));
    }
}
