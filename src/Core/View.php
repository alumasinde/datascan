<?php

declare(strict_types=1);

namespace App\Core;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** Twig with the app's globals, helpers and number formatters. Autoescaping is on. */
final class View
{
    private Environment $twig;

    public function __construct(private readonly Config $config, string $templates, ?string $cacheDir)
    {
        $loader = new FilesystemLoader($templates);
        $this->twig = new Environment($loader, [
            'cache' => $config->debug() ? false : ($cacheDir ?: false),
            'auto_reload' => true,
            'strict_variables' => $config->debug(),
            'autoescape' => 'html',
        ]);
        $this->twig->addGlobal('app', [
            'name' => $config->appName(),
            'tagline' => $config->appTagline(),
            'url' => $config->appUrl(),
            'env' => $config->env(),
            'source_label' => $config->get('DATA_SOURCE_LABEL', 'IEBC'),
        ]);
        $root = $config->rootDir;
        $this->twig->addFunction(new TwigFunction('asset', function (string $path) use ($root): string {
            $file = $root . '/public/assets/' . ltrim($path, '/');
            $v = is_file($file) ? substr(md5((string) filemtime($file) . filesize($file)), 0, 8) : '0';
            return '/assets/' . ltrim($path, '/') . '?v=' . $v;
        }));
        $this->twig->addFunction(new TwigFunction('admin_url', fn (string $p = '') => '/' . $config->adminPrefix() . ($p === '' ? '' : '/' . ltrim($p, '/'))));
        $this->twig->addFunction(new TwigFunction('absolute_url', fn (string $p) => $config->appUrl() . '/' . ltrim($p, '/')));
        $this->twig->addFilter(new TwigFilter('num', [Format::class, 'number']));
        $this->twig->addFilter(new TwigFilter('pct', [Format::class, 'percent']));
        $this->twig->addFilter(new TwigFilter('compact', [Format::class, 'compact']));
        $this->twig->addFilter(new TwigFilter('signed_pct', [Format::class, 'signedPercent']));
        $this->twig->addFilter(new TwigFilter('long_date', [Format::class, 'longDate']));
        $this->twig->addFilter(new TwigFilter('month_year', [Format::class, 'monthYear']));
        $this->twig->addFilter(new TwigFilter('json_attr', fn ($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)));
    }

    public function addGlobal(string $name, mixed $value): void
    {
        $this->twig->addGlobal($name, $value);
    }

    public function render(string $template, array $data = []): string
    {
        return $this->twig->render($template, $data);
    }

    public function twig(): Environment
    {
        return $this->twig;
    }
}
