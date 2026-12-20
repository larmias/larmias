<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Console\Command;

use Exception;
use InvalidArgumentException;
use Larmias\Database\Migration\Config\NamespaceAwareInterface;
use Larmias\Database\Migration\Util\Util;
use RuntimeException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;

use function array_shift;
use function basename;
use function count;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function realpath;
use function sprintf;

class SeedCreateCommand extends AbstractCommand
{
    protected string $name = 'seed:create';

    protected string $description = 'Create a new database seeder';

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getArguments(): array
    {
        return [
            ['name', InputArgument::REQUIRED, 'What is the name of the seeder?'],
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function getOptions(): array
    {
        return [
            ...parent::getOptions(),
            ['path', null, InputOption::VALUE_REQUIRED, 'Specify the path in which to create this seeder'],
            ['template', 't', InputOption::VALUE_REQUIRED, 'Use an alternative template'],
        ];
    }

    /**
     * @throws Exception
     */
    public function handle(): void
    {
        $path = $this->getSeedPath();

        if (! file_exists($path)) {
            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            if ($helper->ask($this->input, $this->output, $this->getCreateSeedDirectoryQuestion())) {
                $this->ensureDirectory($path);
            }
        }

        $this->verifySeedDirectory($path);

        $realPath = realpath($path);
        if ($realPath !== false) {
            $path = $realPath;
        }

        /** @var null|string $className */
        $className = $this->input->getArgument('name');
        $className = (string) $className;

        if (! Util::isValidPhinxClassName($className)) {
            throw new InvalidArgumentException(sprintf(
                'The seed class name "%s" is invalid. Please use CamelCase format',
                $className,
            ));
        }

        // Compute the file path
        $filePath = $path . DIRECTORY_SEPARATOR . $className . '.php';

        if (is_file($filePath)) {
            throw new InvalidArgumentException(sprintf('The file "%s" already exists', basename($filePath)));
        }

        $config = $this->config();

        // Get the alternative template option from the command line.
        /** @var null|string $altTemplate */
        $altTemplate = $this->input->getOption('template');

        // Verify the alternative template file's existence.
        if ($altTemplate && ! is_file($altTemplate)) {
            throw new InvalidArgumentException(sprintf('The template file "%s" does not exist', $altTemplate));
        }

        // Command-line option must have higher priority than value from Config
        if ($altTemplate === null) {
            $altTemplate = $config->getSeedTemplateFile();
            if ($altTemplate !== null && ! is_file($altTemplate)) {
                throw new InvalidArgumentException(sprintf(
                    'The template file `%s` from config does not exist',
                    $altTemplate,
                ));
            }
        }

        // Determine the appropriate mechanism to get the template
        $contents = file_get_contents($altTemplate ?: $this->getSeedTemplateFilename());

        $namespace = $config instanceof NamespaceAwareInterface ? $config->getSeedNamespaceByPath($path) : null;
        $classes = [
            '$namespaceDefinition' => $namespace !== null ? (PHP_EOL . 'namespace ' . $namespace . ';' . PHP_EOL) : '',
            '$namespace' => (string) $namespace,
            '$useClassName' => $config->getSeedBaseClassName(false),
            '$className' => $className,
            '$baseClassName' => $config->getSeedBaseClassName(true),
        ];
        $contents = strtr((string) $contents, $classes);

        if (file_put_contents($filePath, $contents) === false) {
            throw new RuntimeException(sprintf('The file "%s" could not be written to', $path));
        }

        $this->output->writeln('<info>using seed base class</info> ' . $classes['$useClassName'], $this->verbosityLevel);
        $this->output->writeln('<info>created</info> ' . Util::relativePath($filePath), $this->verbosityLevel);
    }

    protected function getCreateSeedDirectoryQuestion(): ConfirmationQuestion
    {
        return new ConfirmationQuestion('Create seeds directory? [y]/n ', true);
    }

    /**
     * @param string[] $paths
     */
    protected function getSelectSeedPathQuestion(array $paths): ChoiceQuestion
    {
        return new ChoiceQuestion('Which seeds path would you like to use?', $paths, 0);
    }

    /**
     * Returns the seed path to create the seeder in.
     *
     * @throws Exception
     */
    protected function getSeedPath(): string
    {
        // First, try the non-interactive option:
        $path = $this->input->getOption('path');

        if (! empty($path)) {
            return (string) $path;
        }

        $paths = $this->config()->getSeedPaths();

        // No paths? That's a problem.
        if (empty($paths)) {
            throw new Exception('No seed paths set in your migration configuration file.');
        }

        $paths = Util::globAll($paths);

        if (empty($paths)) {
            throw new Exception(
                'You probably used curly braces to define seed path in your migration configuration file, '
                . 'but no directories have been matched using this pattern. '
                . 'You need to create a seed directory manually.',
            );
        }

        // Only one path set, so select that:
        if (count($paths) === 1) {
            return (string) array_shift($paths);
        }

        /** @var QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $question = $this->getSelectSeedPathQuestion($paths);

        return (string) $helper->ask($this->input, $this->output, $question);
    }
}
