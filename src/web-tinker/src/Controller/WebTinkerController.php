<?php

declare(strict_types=1);

namespace Larmias\WebTinker\Controller;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\HttpServer\Contracts\RequestInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Larmias\WebTinker\Tinker;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use function Larmias\Support\make;

class WebTinkerController
{
    protected ?string $html = null;

    private array $staticFiles = [];

    private string $staticId;

    public function __construct(
        protected ContainerInterface $container,
        protected ConfigInterface    $config,
        protected RequestInterface   $request,
        protected ResponseInterface  $response,
    )
    {
        $this->staticId = uniqid();
    }

    public function index(): PsrResponseInterface
    {
        if (!$this->html) {
            $this->html = file_get_contents(__DIR__ . '/../../resource/view/web-tinker.php');
        }

        $path = $this->request->input('path') ?: $this->config->get('web-tinker.path', '/tinker');
        $theme = $this->request->input('theme') ?: $this->config->get('web-tinker.theme', 'auto');

        $variables = [
            '{{ $path }}' => $path,
            '{{ $theme }}' => $theme,
            '{{ $id }}' => $this->staticId,
        ];

        $contents = strtr($this->html, $variables);

        return $this->response->html($contents);
    }

    public function execute(RequestInterface $request)
    {
        $validated = $request->all();

        $tinker = make(Tinker::class);

        return $tinker->execute($validated['code']);
    }

    public function renderStaticFile(RequestInterface $request, ResponseInterface $response): PsrResponseInterface
    {
        [$file, $contentType] = match ($request->route('file')) {
            'app.css' => [__DIR__ . '/../../public/app.css', 'text/css'],
            'app.js' => [__DIR__ . '/../../public/app.js', 'application/javascript'],
            default => ['', ''],
        };

        if (!isset($this->staticFiles[$file])) {
            if (!file_exists($file)) {
                return $response->html('')->withStatus(404);
            }

            $this->staticFiles[$file] = file_get_contents($file);
        }

        return $response->raw($this->staticFiles[$file])->withHeader('Content-Type', $contentType);
    }
}
