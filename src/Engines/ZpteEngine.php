<?php

declare(strict_types=1);

namespace PhpTemplateBench\Engines;

use Composer\InstalledVersions;
use PhpTemplateBench\EngineAdapter;
use Zandy_Template;

/**
 * ZPTE (Zandy PHP Template Engine) adapter.
 *
 * Compile scope = Zandy_Template::parse() — structural validation fused
 * with codegen, pure in-memory (no lint subprocess, no render). Aligned
 * with Twig's load() / Blade's compile().
 *
 * Render scope = Zandy_Template::outString() — the full production entry:
 * path guards, freshness validation, compiled-artifact include.
 */
final class ZpteEngine implements EngineAdapter
{
    private string $cacheDir = '';
    private string $tplDir = '';
    private string $productSyntax;
    private string $displayName;

    /**
     * @param string $productSyntax 产物语法形态（heredoc/nowdoc/quote/native）
     * @param string $displayName 展示名（默认形态为 ZPTE，其余 ZPTE-<form>）
     */
    public function __construct(string $productSyntax = 'heredoc', string $displayName = 'ZPTE')
    {
        $this->productSyntax = $productSyntax;
        $this->displayName = $displayName;
    }

    public function name(): string
    {
        return $this->displayName;
    }

    public function version(): string
    {
        return InstalledVersions::getPrettyVersion('zandy/php-template-engine') ?? '';
    }

    public function available(): bool
    {
        return class_exists(Zandy_Template::class);
    }

    public function init(): void
    {
        $pid = getmypid();
        // 形态引擎确定性：清除 ZPTE_PRODUCT_SYNTAX 环境覆盖（env > siteConf），
        // 保证本实例的形态由 siteConf 唯一决定
        putenv('ZPTE_PRODUCT_SYNTAX');
        $this->cacheDir = sys_get_temp_dir() . "/ptb_zpte_{$this->productSyntax}_cache_{$pid}/";
        $this->tplDir = sys_get_temp_dir() . "/ptb_zpte_{$this->productSyntax}_tpl_{$pid}/";
        @mkdir($this->cacheDir, 0777, true);
        @mkdir($this->tplDir, 0777, true);
        $GLOBALS['siteConf'] = array(
            'tplDir' => $this->tplDir,
            'tplBaseDir' => dirname($this->tplDir),
            'tplCacheBaseDir' => $this->cacheDir,
            'tpl_product_syntax' => $this->productSyntax,
            // G2：freshness 口径（strict 默认；fast = 非 tie 指纹键去内容
            // 判据，见引擎 docs/specs/2026-12-08-render-hotpath-perf-design.md）
            'tpl_freshness_mode' => getenv('PTB_ZPTE_FRESHNESS_MODE') ?: 'strict',
        );
    }

    public function prepare(string $tpl): void
    {
        // Untimed: write source, then one full production render so the
        // compiled artifact exists on disk (render rounds are cache hits).
        file_put_contents($this->tplDir . 'bench.htm', $tpl);
        $GLOBALS['a'] = true;
        $GLOBALS['items'] = array('x');
        Zandy_Template::outString('bench.htm', $this->tplDir, $this->cacheDir);
        unset($GLOBALS['a'], $GLOBALS['items']);
    }

    public function compile(string $tpl, string $salt): void
    {
        // 口径对齐（Twig load / Blade compile 均含产物落盘）：ZPTE 编译
        // 同样计入产物写入——codegen + persist，无 lint 子进程、无渲染。
        // （此前为纯内存 parse，漏计落盘，对 ZPTE 不公平——方法论审计修正）
        $code = Zandy_Template::parse($tpl . '<!--{* ' . $salt . ' *}-->', $this->tplDir, $this->cacheDir);
        file_put_contents($this->cacheDir . 'bench_compiled.php', $code);
    }

    public function render(array $data): string
    {
        // 场景数据全量注入 $GLOBALS（outString 生产口径：模板变量来自
        // 全局/白名单作用域）——渲染后清理，避免跨渲染残留
        foreach ($data as $k => $v) {
            $GLOBALS[$k] = $v;
        }
        $out = Zandy_Template::outString('bench.htm', $this->tplDir, $this->cacheDir);
        foreach ($data as $k => $v) {
            unset($GLOBALS[$k]);
        }
        return $out;
    }

    public function translateSynthetic(string $zpteTemplate): string
    {
        return $zpteTemplate; // ZPTE native syntax — identity translation
    }

    public function persistArtifact(string $translated): void
    {
        // compile() = parse(), in-memory only — write the source file
        // and run one full production render (untimed) so the compiled
        // artifact exists for the steady-state render scope.
        file_put_contents($this->tplDir . 'bench.htm', $translated);
        $GLOBALS['a'] = true;
        $GLOBALS['items'] = array('x');
        Zandy_Template::outString('bench.htm', $this->tplDir, $this->cacheDir);
        unset($GLOBALS['a'], $GLOBALS['items']);
    }

    public function clearCompiledArtifacts(): void
    {
        self::nukeTree($this->cacheDir);
        @mkdir($this->cacheDir, 0777, true);
    }

    public function setAutoEscape(bool $on): void
    {
        $GLOBALS['siteConf']['auto_escape'] = $on;
    }

    public function ageSource(): void
    {
        // G3 aged 变体：模板 mtime 拨旧 1 小时（生产常态——源文件早于
        // 最近一次编译），使渲染走非 tie（D-02）分支
        touch($this->tplDir . 'bench.htm', time() - 3600);
    }

    private static function nukeTree(string $dir): void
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
