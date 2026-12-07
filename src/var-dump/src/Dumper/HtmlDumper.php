<?php

declare(strict_types=1);

namespace Larmias\VarDumper\Dumper;

use Larmias\VarDumper\Contracts\DumperInterface;
use Symfony\Component\VarDumper\Caster\ReflectionCaster;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\HtmlDumper as SymfonyHtmlDumper;

class HtmlDumper implements DumperInterface
{
    /**
     * @param array $vars
     * @return string
     */
    public function format(array $vars): string
    {
        ob_start();
        $cloner = new VarCloner();
        $cloner->addCasters(ReflectionCaster::UNSET_CLOSURE_FILE_INFO);
        $symfonyDumper = new SymfonyHtmlDumper();
        foreach ($vars as $var) {
            $symfonyDumper->dump($cloner->cloneVar($var));
        }
        return (string)ob_get_clean();
    }
}