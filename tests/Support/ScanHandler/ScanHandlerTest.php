<?php

declare(strict_types=1);

namespace LarmiasTest\Support\ScanHandler;

use Larmias\Support\ScanHandler\PcntlScanHandler;
use Larmias\Support\ScanHandler\ProcScanHandler;
use Larmias\Support\ScanHandler\ScanHandlerFactory;
use Larmias\Support\ScanHandler\ScanHandlerInterface;
use Larmias\Support\ScanHandler\Scanned;
use LarmiasTest\Support\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ScanHandlerTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(ProcScanHandler::SCAN_PROC_WORKER);
        unset($_ENV[ProcScanHandler::SCAN_PROC_WORKER]);
        parent::tearDown();
    }

    public function testFactoryReturnsExpectedHandler(): void
    {
        $handler = (new ScanHandlerFactory())->make();

        $this->assertInstanceOf(ScanHandlerInterface::class, $handler);
        $expected = extension_loaded('pcntl') ? PcntlScanHandler::class : ProcScanHandler::class;
        $this->assertInstanceOf($expected, $handler);
    }

    public function testScanned(): void
    {
        $this->assertTrue((new Scanned(true))->isScanned());
        $this->assertFalse((new Scanned(false))->isScanned());
    }

    public function testProcScanHandlerDefaultsAndAccessors(): void
    {
        $handler = new ProcScanHandler();

        $this->assertSame(PHP_BINARY, $handler->getBin());
        $this->assertNotSame('', $handler->getStub());

        $handler->setBin('/custom/php');
        $handler->setStub('/custom/stub.php');
        $this->assertSame('/custom/php', $handler->getBin());
        $this->assertSame('/custom/stub.php', $handler->getStub());
    }

    public function testProcScanHandlerSkipsChildProcess(): void
    {
        putenv(ProcScanHandler::SCAN_PROC_WORKER . '=true');
        $_ENV[ProcScanHandler::SCAN_PROC_WORKER] = 'true';

        $scanned = (new ProcScanHandler())->scan();

        $this->assertInstanceOf(Scanned::class, $scanned);
        $this->assertFalse($scanned->isScanned());
    }
}
