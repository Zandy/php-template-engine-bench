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
    private string $tplName = 'bench.twig';
    private bool $reuseEnvironment = false;
    private ?Environment $sharedEnv = null;

    /**
     * @param bool $reuseEnvironment true=渲染复用同一 Environment（真实应用
     * 形态——框架对象一次构建多次渲染）；false=每渲染 new Environment
     * （朴素用法，含框架构建开销）。用于「稳态渲染」对照口径。
     */
    public function __construct(bool $reuseEnvironment = false)
    {
        $this->reuseEnvironment = $reuseEnvironment;
        $this->tplName = $reuseEnvironment ? 'bench-reused.twig' : 'bench.twig'; // 变体隔离模板名——FPM 单 worker 跨请求/引擎共享 PHP 类定义，同名模板会让后跑引擎命中先跑引擎的编译类（编译测量被污染）
    }

    public function name(): string
    {
        return $this->reuseEnvironment ? 'Twig-reused' : 'Twig';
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
        $this->loader = new ArrayLoader(array($this->tplName => ''));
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

    public function prepareAux(array $files): void
    {
        // 继承基模板注册进 ArrayLoader（子模板编译期解析父模板）；
        // 磁盘缓存键含源码哈希，跨场景天然隔离
        foreach ($files as $name => $content) {
            $this->loader->setTemplate($name, $content);
        }
    }

    public function prepare(string $tpl, array $data = array()): void
    {
        $this->loader->setTemplate($this->tplName, $tpl);
        // 场景切换：共享 Environment 按模板名缓存编译类——必须失效重建，
        // 否则跨场景复用到旧模板（输出错位）
        $this->sharedEnv = null;
        $this->newEnvironment()->load($this->tplName);
    }

    public function compile(string $tpl, string $salt): void
    {
        // Salt comment changes the source → cache invalidated → full recompile.
        // 注意：不重置 sharedEnv——渲染稳态依赖跨轮复用同一 Environment
        //（其内存编译类缓存使渲染轮零构建零重编译；盐注释被 Twig 剥离，
        // 各轮输出逐字节一致）。场景切换由 prepare() 重置
        $this->loader->setTemplate($this->tplName, $tpl . '{# ' . $salt . ' #}');
        $this->newEnvironment()->load($this->tplName);
    }

    public function render(array $data): string
    {
        // 稳态对照口径：复用 Environment 时框架对象零构建成本
        if ($this->reuseEnvironment) {
            if ($this->sharedEnv === null) {
                $this->sharedEnv = $this->newEnvironment();
            }
            return $this->sharedEnv->render($this->tplName, $data);
        }
        return $this->newEnvironment()->render($this->tplName, $data);
    }

    public function translateSynthetic(string $zpteTemplate): string
    {
        $s = str_replace('<!--{if $a}-->', '{% if a %}', $zpteTemplate);
        $s = str_replace('<!--{/if}-->', '{% endif %}', $s);
        $s = str_replace('<!--{foreach $items as $it}-->', '{% for it in items %}', $s);
        $s = str_replace('<!--{/foreach}-->', '{% endfor %}', $s);
        return str_replace('{$it}', '{{ it }}', $s);
    }

    public function persistArtifact(string $translated, array $data = array()): void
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

    public function ageSource(): void
    {
        // no-op：模板源在 ArrayLoader（内存，无文件系统源可拨旧），且
        // auto_reload=false 为 Twig 文档化生产配置——新鲜度比较本就不发生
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
