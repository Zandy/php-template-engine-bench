<?php

declare(strict_types=1);

namespace PhpTemplateBench\Engines;

use Composer\InstalledVersions;
use PhpTemplateBench\EngineAdapter;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Twig adapter (twig/twig ^3.0).
 *
 * Compile scope = Environment::load() (parse AST → lower to PHP class,
 * cached on disk). Render scope = Environment::render() with the warm
 * on-disk cache (auto_reload disabled — Twig's production default when
 * debug is off, matching how most applications run Twig).
 */
final class TwigEngine implements EngineAdapter
{
    private string $cacheDir = '';
    private bool $autoEscape = true;
    private ArrayLoader $loader;

    public function name(): string
    {
        return 'Twig';
    }

    public function version(): string
    {
        return InstalledVersions::getPrettyVersion('twig/twig') ?? '';
    }

    public function available(): bool
    {
        return class_exists(Environment::class);
    }

    public function init(): void
    {
        $pid = getmypid();
        $this->cacheDir = sys_get_temp_dir() . "/ptb_twig_cache_{$pid}/";
        @mkdir($this->cacheDir, 0777, true);
        $this->loader = new ArrayLoader(array('bench.twig' => ''));
    }

    private function newEnvironment(): Environment
    {
        // auto_reload defaults to false when debug is off — Twig's
        // documented production configuration.
        return new Environment($this->loader, array(
            'cache' => $this->cacheDir,
            'autoescape' => $this->autoEscape ? 'html' : false,
        ));
    }

    public function prepare(string $tpl): void
    {
        $this->loader->setTemplate('bench.twig', $tpl);
        $this->newEnvironment()->load('bench.twig');
    }

    public function compile(string $tpl, string $salt): void
    {
        // Salt comment changes the source → cache invalidated → full recompile.
        $this->loader->setTemplate('bench.twig', $tpl . '{# ' . $salt . ' #}');
        $this->newEnvironment()->load('bench.twig');
    }

    public function render(array $data): string
    {
        return $this->newEnvironment()->render('bench.twig', $data);
    }

    public function translateSynthetic(string $zpteTemplate): string
    {
        $s = str_replace('<!--{if $a}-->', '{% if a %}', $zpteTemplate);
        $s = str_replace('<!--{/if}-->', '{% endif %}', $s);
        $s = str_replace('<!--{foreach $items as $it}-->', '{% for it in items %}', $s);
        $s = str_replace('<!--{/foreach}-->', '{% endfor %}', $s);
        return str_replace('{$it}', '{{ it }}', $s);
    }

    public function persistArtifact(string $translated): void
    {
        // compile() already persisted the compiled class on disk — no-op.
    }

    public function clearCompiledArtifacts(): void
    {
        $this->nukeTree($this->cacheDir);
        @mkdir($this->cacheDir, 0777, true);
    }

    public function setAutoEscape(bool $on): void
    {
        $this->autoEscape = $on;
    }

    private function nukeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        if (is_dir($dir)) {
            @rmdir($dir);
        }
    }
}
