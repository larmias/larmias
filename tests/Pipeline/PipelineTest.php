<?php

declare(strict_types=1);

namespace LarmiasTest\Pipeline;

use Larmias\Pipeline\Pipeline;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class PipelineTest extends TestCase
{
    public function testBasicPipeline(): void
    {
        $pipeline = new Pipeline();
        $result = $pipeline
            ->send('initial')
            ->through([
                function ($passable, $next) {
                    return $next($passable . '|step1');
                },
                function ($passable, $next) {
                    return $next($passable . '|step2');
                },
            ])
            ->then(function ($passable) {
                return $passable . '|final';
            });

        $this->assertEquals('initial|step1|step2|final', $result);
    }
}
