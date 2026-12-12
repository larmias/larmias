<?php

declare(strict_types=1);

namespace LarmiasTest\Paginator;

use Larmias\Paginator\Driver\Bootstrap;
use Larmias\Support\Reflection\ClassInvoker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class BootstrapTest extends TestCase
{
    public function testRenderSimplePagination(): void
    {
        $items = [1, 2, 3, 4, 5];
        $bootstrap = new Bootstrap($items, 2, 1, null, true);

        $output = $bootstrap->render();

        $this->assertStringContainsString('<ul class="pager">', $output);
        $this->assertStringContainsString('&laquo;', $output);
        $this->assertStringContainsString('&raquo;', $output);
    }

    public function testRenderFullPagination(): void
    {
        $items = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
        $bootstrap = new Bootstrap($items, 3, 1, 10, false);

        $output = $bootstrap->render();

        $this->assertStringContainsString('<ul class="pagination">', $output);
        $this->assertStringContainsString('&laquo;', $output);
        $this->assertStringContainsString('&raquo;', $output);
    }

    public function testRenderNoPages(): void
    {
        $items = [1, 2];
        $bootstrap = new Bootstrap($items, 5, 1, 2, false);

        $output = $bootstrap->render();

        $this->assertEquals('', $output);
    }

    public function testGetPreviousButton(): void
    {
        $items = [1, 2, 3, 4, 5];
        $bootstrap = new Bootstrap($items, 2, 2, 5, false);

        $previousButton = $this->invokeMethod($bootstrap, 'getPreviousButton');

        $this->assertStringContainsString('<a class="page-link" href=', $previousButton);
        $this->assertStringContainsString('1', $previousButton);
        $this->assertStringNotContainsString('disabled', $previousButton);
    }

    public function testGetPreviousButtonFirstPage(): void
    {
        $items = [1, 2, 3, 4, 5];
        $bootstrap = new Bootstrap($items, 2, 1, 5, false);

        $previousButton = $this->invokeMethod($bootstrap, 'getPreviousButton');

        $this->assertStringContainsString('disabled', $previousButton);
        $this->assertStringContainsString('&laquo;', $previousButton);
    }

    public function testGetNextButton(): void
    {
        $items = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
        $bootstrap = new Bootstrap($items, 3, 2, 10, false);

        $nextButton = $this->invokeMethod($bootstrap, 'getNextButton');

        $this->assertStringContainsString('<a class="page-link" href=', $nextButton);
        $this->assertStringContainsString('3', $nextButton);
        $this->assertStringNotContainsString('disabled', $nextButton);
    }

    public function testGetNextButtonLastPage(): void
    {
        $items = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
        $bootstrap = new Bootstrap($items, 3, 4, 10, false);

        $nextButton = $this->invokeMethod($bootstrap, 'getNextButton');

        $this->assertStringContainsString('disabled', $nextButton);
        $this->assertStringContainsString('&raquo;', $nextButton);
    }

    public function testGetLinksSimpleMode(): void
    {
        $items = [1, 2, 3, 4, 5];
        $bootstrap = new Bootstrap($items, 2, 1, null, true);

        $links = $this->invokeMethod($bootstrap, 'getLinks');

        $this->assertEquals('', $links);
    }

    public function testGetLinksSmallPageCount(): void
    {
        $items = [1, 2, 3, 4, 5, 6, 7, 8, 9]; // 9 items, 3 per page = 3 pages
        $bootstrap = new Bootstrap($items, 3, 2, 9, false);

        $links = $this->invokeMethod($bootstrap, 'getLinks');

        $this->assertStringContainsString('1', $links);
        $this->assertStringContainsString('2', $links);
        $this->assertStringContainsString('3', $links);
        $this->assertStringNotContainsString('...', $links); // No dots since page count is small
    }

    public function testGetLinksLargePageCountWithSlider(): void
    {
        $items = range(1, 100); // 100 items, 2 per page = 50 pages
        $bootstrap = new Bootstrap($items, 2, 25, 100, false);

        $links = $this->invokeMethod($bootstrap, 'getLinks');

        $this->assertStringContainsString('...', $links); // Should contain dots
        $this->assertStringContainsString('25', $links); // Current page should be highlighted
    }

    public function testGetAvailablePageWrapper(): void
    {
        $items = [1, 2, 3];
        $bootstrap = new Bootstrap($items, 2, 1, 3, false);

        $wrapper = $this->invokeMethod($bootstrap, 'getAvailablePageWrapper', ['/test', '2']);

        $this->assertStringContainsString('<li class="page-item">', $wrapper);
        $this->assertStringContainsString('<a class="page-link" href="/test">', $wrapper);
        $this->assertStringContainsString('2', $wrapper);
        $this->assertStringNotContainsString('active', $wrapper);
    }

    public function testGetDisabledTextWrapper(): void
    {
        $items = [1, 2, 3];
        $bootstrap = new Bootstrap($items, 2, 1, 3, false);

        $wrapper = $this->invokeMethod($bootstrap, 'getDisabledTextWrapper', ['...']);

        $this->assertStringContainsString('<li class="page-item disabled">', $wrapper);
        $this->assertStringContainsString('...', $wrapper);
    }

    public function testGetActivePageWrapper(): void
    {
        $items = [1, 2, 3];
        $bootstrap = new Bootstrap($items, 2, 1, 3, false);

        $wrapper = $this->invokeMethod($bootstrap, 'getActivePageWrapper', ['1']);

        $this->assertStringContainsString('<li class="page-item active">', $wrapper);
        $this->assertStringContainsString('1', $wrapper);
    }

    public function testGetDots(): void
    {
        $items = [1, 2, 3];
        $bootstrap = new Bootstrap($items, 2, 1, 3, false);

        $dots = $this->invokeMethod($bootstrap, 'getDots');

        $this->assertStringContainsString('<li class="page-item disabled">', $dots);
        $this->assertStringContainsString('...', $dots);
    }

    public function testGetUrlLinks(): void
    {
        $items = [1, 2, 3];
        $bootstrap = new Bootstrap($items, 2, 1, 3, false);

        $urls = [1 => '/page/1', 2 => '/page/2'];
        $links = $this->invokeMethod($bootstrap, 'getUrlLinks', [$urls]);

        $this->assertStringContainsString('/page/2', $links);
    }

    public function testGetPageLinkWrapper(): void
    {
        $items = [1, 2, 3];
        $bootstrap = new Bootstrap($items, 2, 1, 3, false);

        // Test non-current page
        $link = $this->invokeMethod($bootstrap, 'getPageLinkWrapper', ['/page/2', '2']);
        $this->assertStringContainsString('href="/page/2"', $link);
        $this->assertStringNotContainsString('active', $link);

        // Test current page
        $link = $this->invokeMethod($bootstrap, 'getPageLinkWrapper', ['/page/1', '1']);
        $this->assertStringContainsString('active', $link);
        $this->assertStringNotContainsString('href=', $link);
    }

    public function testRenderWithCustomOptions(): void
    {
        $items = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
        $options = [
            'path' => '/custom',
            'query' => ['sort' => 'name'],
            'fragment' => 'content',
        ];
        $bootstrap = new Bootstrap($items, 3, 2, 10, false, $options);

        $output = $bootstrap->render();

        $this->assertStringContainsString('/custom?', $output);
        $this->assertStringContainsString('sort=name', $output);
        $this->assertStringContainsString('#content', $output);
    }

    /**
     * 使用反射调用私有/受保护方法的辅助函数.
     *
     * @return mixed
     */
    private function invokeMethod(object $object, string $methodName, array $parameters = [])
    {
        return ClassInvoker::make($object)->invoke($methodName, $parameters);
    }
}
