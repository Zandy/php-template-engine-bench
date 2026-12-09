<?php

declare(strict_types=1);

/**
 * PHP Template Engine Bench — cross-engine compile & render benchmark
 * across multiple scenarios (text-page / data-table / deep-nest).
 *
 * Production-mode scopes, subprocess isolation, median of N rounds,
 * per-scenario cross-engine output md5 equality validation.
 * See README.md / docs/methodology.md for the full scope contract and
 * docs/lessons.md for measurement pitfalls we caught (and fixed) on
 * our own numbers.
 *
 * Usage:
 *   php bin/bench.php [sizeKB] [rounds] [--engine=Name] [--format=table|markdown]
 */

// 开发版基准：PTB_ZPTE_PATH 指向本地引擎源码（仓库 Template.php）时
// 优先加载——必须早于 vendor/autoload（引擎包的 files 自动加载会在
// autoload 初始化时装载发行版 Template.php；此处先装载开发版，
// builtin.php 的 class_exists 守卫随即跳过发行版）
$ptbLocalEngine = getenv('PTB_ZPTE_PATH');
if ($ptbLocalEngine !== false && $ptbLocalEngine !== '' && is_file($ptbLocalEngine)) {
    require_once $ptbLocalEngine;
}

require __DIR__ . '/../vendor/autoload.php';

use PhpTemplateBench\BenchRunner;
use PhpTemplateBench\Engines\BladeEngine;
use PhpTemplateBench\Engines\SmartyEngine;
use PhpTemplateBench\Engines\TwigEngine;
use PhpTemplateBench\Engines\ZpteEngine;
use PhpTemplateBench\Scenario;

$sizeKB = 200;
$rounds = 5;
$onlyEngine = '';
$format = 'table';
$aged = in_array('--aged', $argv, true); // G3 aged 变体：模板 mtime 拨旧（非 tie 生产形态）
$posArgs = array();

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--engine=(.+)$/', $arg, $m)) {
        $onlyEngine = $m[1];
    } elseif (preg_match('/^--format=(.+)$/', $arg, $m)) {
        $format = $m[1];
    } elseif ($arg === '--aged') {
        // 已在上面记录
    } elseif (preg_match('/^\d+$/', $arg)) {
        $posArgs[] = (int) $arg;
    }
}
if (isset($posArgs[0])) {
    $sizeKB = max(10, $posArgs[0]);
}
if (isset($posArgs[1])) {
    $rounds = max(3, $posArgs[1]);
}

/** 场景清单（新增场景在此注册——real-page/fragment-page 为 2026-12-08 并发批次扩展） */
function ptb_scenarios(int $sizeKB): array
{
    return array(
        Scenario::textPage($sizeKB),
        Scenario::dataTable(),
        Scenario::deepNest(),
        Scenario::realPage($sizeKB),
        Scenario::fragmentPage(),
        Scenario::inheritancePage(),
        Scenario::componentPage(),
        Scenario::i18nPage(),
    );
}

/** All known engine adapters; unavailable ones are skipped. */
function ptb_engines(): array
{
    $engines = array(
        // ZPTE 四产物语法形态（v1.20.0 起默认 quote——并发吞吐 +96%、
        // 单 worker 2.2×；headline ZPTE 列 = quote 形态）
        new ZpteEngine('quote', 'ZPTE'),
        new ZpteEngine('heredoc', 'ZPTE-heredoc'),
        new ZpteEngine('nowdoc', 'ZPTE-nowdoc'),
        new ZpteEngine('native', 'ZPTE-native'),
        new TwigEngine(),
        // 稳态渲染对照：复用 Environment 的真实应用形态（框架零构建成本）
        new TwigEngine(true),
        new SmartyEngine(),
        new BladeEngine(),
    );
    return array_values(array_filter($engines, static fn ($e) => $e->available()));
}

/** Spawn an isolated subprocess for one engine (memory peak requires it). */
function ptb_run_isolated(string $engine, int $sizeKB, int $rounds, string $format, bool $aged = false): int
{
    // opcache 与 file_update_protection 状态继承父进程（bench-env 经 -d
    // 控制；默认 opcache 开、保护窗 2s=PHP 默认）
    $opcEnable = ini_get('opcache.enable') ? '1' : '0';
    $opcCli = ini_get('opcache.enable_cli') ? '1' : '0';
    $fup = ini_get('opcache.file_update_protection');
    $fup = ($fup === false || $fup === '') ? '2' : $fup;
    $cmd = escapeshellarg(PHP_BINARY)
        . ' -d opcache.enable=' . $opcEnable . ' -d opcache.enable_cli=' . $opcCli
        // 渲染口径的 file_update_protection 由父进程（bench-env）控制：
        // prot0=出窗稳态、prot2=窗内（部署后 2s）——两态并列实测
        . ' -d opcache.file_update_protection=' . $fup . ' '
        . escapeshellarg(__FILE__)
        . ' ' . escapeshellarg((string) $sizeKB) . ' ' . escapeshellarg((string) $rounds)
        . ' --engine=' . escapeshellarg($engine)
        . ' --format=' . escapeshellarg($format)
        . ($aged ? ' --aged' : '')
        . ' 2>&1';
    $lines = array();
    $code = 0;
    exec($cmd, $lines, $code);
    $sums = array();
    foreach ($lines as $line) {
        // CHECKSUM 行收集（父模式跨引擎一致性断言的数据源）
        if (preg_match('/^CHECKSUM scenario=(\S+) md5=([0-9a-f]{32})$/', trim($line), $m)) {
            $sums[$m[1]] = $m[2];
        }
        if ($line !== '' && !str_starts_with($line, 'PHP Warning') && !str_starts_with($line, 'Warning')) {
            echo $line, "\n";
        }
    }
    return array('code' => $code, 'checksums' => $sums);
}

$allEngines = ptb_engines();
$scenarios = ptb_scenarios($sizeKB);
$checksums = array(); // scenario => engine => md5

if ($onlyEngine === '') {
    // Parent mode: spawn one isolated subprocess per engine.
    foreach ($allEngines as $engine) {
        $res = ptb_run_isolated($engine->name(), $sizeKB, $rounds, $format, $aged);
        foreach ($res['checksums'] as $scenarioName => $md5) {
            $checksums[$scenarioName][$engine->name()] = $md5;
        }
        if ($res['code'] !== 0) {
            fwrite(STDERR, "[failed] {$engine->name()} subprocess exit {$res['code']}\n");
        }
    }

    // 跨引擎输出一致性断言：同场景各引擎 md5 必须一致——不一致即
    // 非零退出（口径：去除空白后逐字节一致；本断言是基准数字可信的
    // 前提——某引擎渲染错内容时其计时对排名无效，必须拦截）。
    $mismatch = 0;
    foreach ($checksums as $scenarioName => $byEngine) {
        $uniq = array_unique($byEngine);
        if (count($uniq) > 1) {
            ++$mismatch;
            fwrite(STDERR, "[MD5 MISMATCH] scenario={$scenarioName}: "
                . json_encode($byEngine, JSON_UNESCAPED_UNICODE) . "\n");
        }
    }
    if ($mismatch > 0) {
        fwrite(STDERR, "[failed] 跨引擎输出不一致（{$mismatch} 个场景）——基准数字不可信，见上方 MISMATCH 明细\n");
        exit(1);
    }
    exit(0);
}

// Subprocess mode: run exactly one engine (memory peak isolation).
$engines = array_values(array_filter(
    $allEngines,
    static fn ($e) => $e->name() === $onlyEngine
));
if ($engines === array()) {
    fwrite(STDERR, "Unknown engine: {$onlyEngine}\n");
    exit(2);
}
$engine = $engines[0];

// 列头：markdown/table 两种格式都在数据行之前输出一次（此前无列头，
// 裸数据行易被误读列语义——real-page 编译/渲染列误读事故的同源教训）
if ($format === 'markdown') {
    echo "| 场景 | 引擎 | 版本 | 编译ms(中位) | 渲染ms(中位) | 编译峰值内存增量KB | 输出KB | CPUms/渲染(中位) |\n";
    echo "|---|---|---|---|---|---|---|---|\n";
} else {
    printf("%-12s %-8s %-13s %10s %10s %12s %8s\n", '场景', '引擎', '版本', '编译ms', '渲染ms', '峰值ΔKB', '输出KB');
}

foreach ($scenarios as $scenario) {
    $result = (new BenchRunner($engine))->run($scenario, $rounds, $aged);
    $checksums[$scenario->name] = $result->outMd5;
    $engineLabel = $result->name . ($aged ? '·aged' : '');
    if ($format === 'markdown') {
        printf(
            "| %s | %s | %s | %.2f | %.2f | %.0f | %dKB | %.3f |\n",
            $scenario->name,
            $engineLabel,
            $result->version,
            $result->compileMs,
            $result->renderMs,
            $result->peakKB,
            (int) round($result->outBytes / 1024),
            $result->cpuPerRenderMs
        );
    } else {
        printf(
            "%-12s %-8s %-13s %10.2f %10.2f %12.0f %8dKB\n",
            $scenario->name,
            $result->name,
            $engineLabel,
            $result->compileMs,
            $result->renderMs,
            $result->peakKB,
            (int) round($result->outBytes / 1024)
        );
    }
}

// 跨引擎输出一致性：每场景的输出 md5 由父进程聚合核对（本子进程只
// 打印自己的行；父进程负责收集所有子进程行并断言一致）
foreach ($checksums as $scenarioName => $md5) {
    echo "CHECKSUM scenario={$scenarioName} md5={$md5}\n";
}
