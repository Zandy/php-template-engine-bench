<?php

declare(strict_types=1);

namespace PhpTemplateBench\Engines;

use Composer\InstalledVersions;
use PhpTemplateBench\EngineAdapter;
use Smarty\Smarty;

/**
 * Smarty adapter (smarty/smarty ^5.0).
 *
 * Scope note (documented honestly — Smarty 5 privatised its compile
 * API, so an isolated compile is not possible): the compile scope here
 * measures compile + first render together (fetch on a fresh template
 * name with compile_check=false). Renders measure warm fetches of the
 * artifact rebuilt by this round's compile step.
 */
final class SmartyEngine implements EngineAdapter
{
    private string $cacheDir = '';
    private string $viewsDir = '';
    private string $lastName = 'bench_latest.tpl';
    private Smarty $smarty;

    public function name(): string
    {
        return 'Smarty';
    }

    public function version(): string
    {
        return InstalledVersions::getPrettyVersion('smarty/smarty') ?? '';
    }

    public function available(): bool
    {
        return class_exists(Smarty::class);
    }

    public function init(): void
    {
        $pid = getmypid();
        $this->cacheDir = sys_get_temp_dir() . "/ptb_smarty_cache_{$pid}/";
        $this->viewsDir = sys_get_temp_dir() . "/ptb_smarty_views_{$pid}/";
        @mkdir($this->cacheDir, 0777, true);
        @mkdir($this->viewsDir, 0777, true);
        $this->smarty = new Smarty();
        $this->smarty->setCompileDir($this->cacheDir);
        $this->smarty->setCacheDir($this->cacheDir);
        $this->smarty->setTemplateDir($this->viewsDir);
        $this->smarty->compile_check = false; // production mode
        $this->smarty->caching = false;
        $this->smarty->escape_html = true;    // 与 Twig/ZPTE 转义口径对齐
    }

    public function prepareAux(array $files): void
    {
        // 基模板/部件写入 Smarty 模板目录（子模板编译期读源合并）
        foreach ($files as $name => $content) {
            file_put_contents($this->viewsDir . $name, $content);
        }
    }

    public function prepare(string $tpl, array $data = array()): void
    {
        // Warm render: write the steady-state template and fetch once.
        // 暖渲染用真实场景数据（空则占位兜底）——与 ZPTE 侧修复同因：
        // 占位数据对「元素为数组」的形态会执行期报错
        file_put_contents($this->viewsDir . 'bench_latest.tpl', $tpl);
        foreach ($data === array() ? array('a' => true, 'items' => array('x')) : $data as $k => $v) {
            $this->smarty->assign($k, $v);
        }
        $this->smarty->fetch('bench_latest.tpl');
    }

    public function compile(string $tpl, string $salt): void
    {
        // Fresh file name per round: compile artifacts cannot collide,
        // and PHP's own file-stat cache cannot produce false hits after
        // the runner wipes the compile directory. Render rounds fetch
        // the same name — the artifact rebuilt here makes those rounds
        // true cache-hit executions.
        $name = 'bench_' . $salt . '.tpl';
        file_put_contents($this->viewsDir . $name, $tpl . '{* ' . $salt . ' *}');
        // 口径注记：Smarty 5 无独立「编译+落盘」公开 API（编译与渲染在
        // fetch 内交织），本口径用 fetch = 编译+落盘+一次渲染——渲染部分
        // 仅占其编译总量 ~2%（~0.3ms/12ms），不对称方向为不利 Smarty
        //（方法论已披露；Twig load / Blade compile / ZPTE parse+write 均
        // 为纯编译+落盘）
        $this->smarty->fetch($name);
        $this->lastName = $name;
    }

    public function render(array $data): string
    {
        // compile_check=false → warm fetch uses the compiled artifact
        // rebuilt by this round's compile step; the source file is not
        // even stat'ed (production mode).
        foreach ($data as $k => $v) {
            $this->smarty->assign($k, $v);
        }
        return $this->smarty->fetch($this->lastName);
    }

    public function translateSynthetic(string $zpteTemplate): string
    {
        $s = str_replace('<!--{if $a}-->', '{if $a}', $zpteTemplate);
        $s = str_replace('<!--{/if}-->', '{/if}', $s);
        $s = str_replace('<!--{foreach $items as $it}-->', '{foreach $items as $it}', $s);
        $s = str_replace('<!--{/foreach}-->', '{/foreach}', $s);
        return str_replace('{$it}', '{$it}', $s);
    }

    public function persistArtifact(string $translated, array $data = array()): void
    {
        // compile() persisted the compiled artifact via fetch — no-op.
    }

    public function clearCompiledArtifacts(): void
    {
        $this->nukeTree($this->cacheDir);
        @mkdir($this->cacheDir, 0777, true);
    }

    public function setAutoEscape(bool $on): void
    {
        $this->smarty->escape_html = $on;
    }

    public function ageSource(): void
    {
        // G3 aged 变体：模板 mtime 拨旧 1 小时（render fetch 的源文件）
        touch($this->viewsDir . $this->lastName, time() - 3600);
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
