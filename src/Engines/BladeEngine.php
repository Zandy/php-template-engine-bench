<?php

declare(strict_types=1);

namespace PhpTemplateBench\Engines;

use Composer\InstalledVersions;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;
use PhpTemplateBench\EngineAdapter;

/**
 * Blade adapter (illuminate/view).
 *
 * Compile scope = BladeCompiler::compile() (blade → plain PHP file).
 * Render scope = Factory::make()->render() through CompilerEngine —
 * which stats the compiled file on every render (Blade's documented
 * behavior, and the reason its render scope is the slowest of the four).
 * Blade {{ }} always escapes — there is no escape toggle (口径如实标注).
 */
final class BladeEngine implements EngineAdapter
{
    private string $cacheDir = '';
    private string $viewsDir = '';
    private string $lastName = '';
    private Factory $factory;
    private BladeCompiler $compiler;
    /** 本场景写入的 aux 视图文件（prepareAux 清理用） */
    private array $auxWritten = array();

    public function name(): string
    {
        return 'Blade';
    }

    public function version(): string
    {
        return InstalledVersions::getPrettyVersion('illuminate/view') ?? '';
    }

    public function available(): bool
    {
        return class_exists(CompilerEngine::class);
    }

    public function init(): void
    {
        $pid = getmypid();
        $this->cacheDir = sys_get_temp_dir() . "/ptb_blade_cache_{$pid}/";
        $this->viewsDir = sys_get_temp_dir() . "/ptb_blade_views_{$pid}/";
        @mkdir($this->cacheDir, 0777, true);
        @mkdir($this->viewsDir, 0777, true);

        $container = new \Illuminate\Container\Container();
        $events = new Dispatcher($container);
        $resolver = new EngineResolver();
        $this->compiler = new BladeCompiler(new Filesystem(), $this->cacheDir);
        $resolver->register('blade', function () {
            return new CompilerEngine($this->compiler);
        });
        $this->factory = new Factory(
            $resolver,
            new FileViewFinder(new Filesystem(), array($this->viewsDir)),
            $events
        );
        $container->instance('view', $this->factory);
    }

    public function compile(string $tpl, string $salt): void
    {
        // Salt comment changes content — Blade's compiler hashes
        // path+mtime, so same-second rewrites would false-hit otherwise.
        file_put_contents($this->viewsDir . '/bench.blade.php', $tpl . '{{-- ' . $salt . ' --}}');
        $this->compiler->compile($this->viewsDir . '/bench.blade.php');
    }

    public function render(array $data): string
    {
        return $this->factory->make($this->lastName, $data)->render();
    }

    public function prepareAux(array $files): void
    {
        // 陈旧防护同 prepare()：aux 视图按场景给定的内容哈希名落盘 +
        // 清理上一场景 aux 视图/编译产物（Blade isExpired 同秒 mtime
        // 比较会服务陈旧编译——G3 修复的同一缺陷类，aux 不能豁免）
        foreach ($this->auxWritten as $old) {
            @unlink($this->viewsDir . '/' . $old);
            @unlink($this->compiler->getCompiledPath($this->viewsDir . '/' . $old));
        }
        $this->auxWritten = array();
        foreach ($files as $name => $content) {
            $file = $name . '.blade.php';
            file_put_contents($this->viewsDir . '/' . $file, $content);
            @unlink($this->compiler->getCompiledPath($this->viewsDir . '/' . $file));
            $this->auxWritten[] = $file;
        }
    }

    public function prepare(string $tpl, array $data = array()): void
    {
        // G3 场景切换修复：视图名按内容哈希唯一化——Blade isExpired 的
        // mtime 同秒比较判「未过期」时，会把上一场景的编译产物当当前
        // 视图服务（错内容零告警，trace 诊断证实：compiled 从未按新内容
        // 重编译）。每场景独立视图路径 → 独立编译路径 → 零陈旧；
        // 旧视图与旧编译文件顺带清理。
        if (isset($this->lastName) && is_file($this->viewsDir . '/' . $this->lastName . '.blade.php')) {
            @unlink($this->viewsDir . '/' . $this->lastName . '.blade.php');
            @unlink($this->compiler->getCompiledPath($this->viewsDir . '/' . $this->lastName . '.blade.php'));
        }
        $this->lastName = 'bench_' . md5($tpl);
        file_put_contents($this->viewsDir . '/' . $this->lastName . '.blade.php', $tpl);
        @unlink($this->compiler->getCompiledPath($this->viewsDir . '/' . $this->lastName . '.blade.php'));
    }

    public function translateSynthetic(string $zpteTemplate): string
    {
        $s = str_replace('<!--{if $a}-->', '@if($a)', $zpteTemplate);
        $s = str_replace('<!--{/if}-->', '@endif', $s);
        $s = str_replace('<!--{foreach $items as $it}-->', '@foreach($items as $it)', $s);
        $s = str_replace('<!--{/foreach}-->', '@endforeach', $s);
        return str_replace('{$it}', '{{ $it }}', $s);
    }

    public function persistArtifact(string $translated, array $data = array()): void
    {
        // compile() persisted the compiled PHP file — no-op.
    }

    public function clearCompiledArtifacts(): void
    {
        $this->nukeTree($this->cacheDir);
        @mkdir($this->cacheDir, 0777, true);
    }

    public function setAutoEscape(bool $on): void
    {
        // Blade {{ }} 总是转义——无开关（口径如实标注）。
    }

    public function ageSource(): void
    {
        // G3 aged 变体：模板 mtime 拨旧 1 小时（Blade isExpired 比较 mtimes）
        touch($this->viewsDir . '/bench.blade.php', time() - 3600);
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
