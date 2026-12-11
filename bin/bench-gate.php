<?php

declare(strict_types=1);

/**
 * 性能回归门禁（P2：持续基准回归防御）
 *
 * 对已入库基线（baselines.json）复测 headline 场景，超阈值即非零退出：
 *   - ZPTE headline 渲染中位数：回归 > max-regression（默认 10%）→ FAIL
 *   - Twig 参照列：|Δ| > reference-drift（默认 25%）→ WARN（环境漂移，
 *     机器噪声不判 FAIL——参照列用于识别"这次跑的环境变了"）
 *   - 并发吞吐（6 worker）：ZPTE 回归 > max-regression → FAIL
 *
 * 用法：
 *   php bin/bench-gate.php                 # 对基线复测并出裁决
 *   php bin/bench-gate.php --record        # 以本次实测重录基线（发版时用）
 *   php bin/bench-gate.php --max-regression=10
 *
 * 前置：baselines.json 必须在【测量口径与代码状态一致】时用 --record 生成；
 * 口径变化（引擎默认形态/编译器世代戳/机器更换）后必须重录。
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅支持 CLI\n");
    exit(2);
}

$benchRoot = dirname(__DIR__);
$baselineFile = $benchRoot . '/baselines.json';
$historyFile = $benchRoot . '/results/history.jsonl';
$maxRegression = 10.0; // %
$referenceDrift = 25.0; // %
$absMinMs = 0.02; // 绝对下限——headline 数值小时防百分比抖动误判（双条件业界通行）
$record = in_array('--record', $argv, true);
$trend = in_array('--trend', $argv, true);
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--max-regression=([\d.]+)$/', $arg, $m)) {
        $maxRegression = (float) $m[1];
    } elseif (preg_match('/^--abs-min-ms=([\d.]+)$/', $arg, $m)) {
        $absMinMs = (float) $m[1];
    }
}

// ── 趋势查看：history.jsonl 最近条目（吞吐/渲染中位轨迹）──────────
if ($trend) {
    if (!is_file($historyFile)) {
        echo "尚无趋势数据（{$historyFile} 不存在）——先跑一次不带 --trend 的门禁即入库\n";
        exit(0);
    }
    $lines = file($historyFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $tail = array_slice($lines, -8);
    printf("%-24s %-10s %-10s %-12s %-12s\n", '时间', 'ZPTE渲染', 'Twig渲染', 'ZPTE并发', 'Twig并发');
    foreach ($tail as $line) {
        $e = json_decode($line, true);
        if (!is_array($e)) {
            continue;
        }
        printf("%-24s %-10s %-10s %-12s %-12s\n",
            substr((string) ($e['at'] ?? ''), 0, 19),
            (string) ($e['headline']['ZPTE_text-page'] ?? '-'),
            (string) ($e['headline']['Twig_text-page'] ?? '-'),
            (string) ($e['concurrent']['ZPTE'] ?? '-'),
            (string) ($e['concurrent']['Twig'] ?? '-'),
        );
    }
    exit(0);
}

$phpFlags = '-d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d memory_limit=512M';

/** 跑 bench 单引擎 200KB×9 轮，返回 scenario => render 中位（ms） */
function runHeadline(string $engine): array
{
    global $phpFlags;
    $cmd = PHP_BINARY . " {$phpFlags} " . escapeshellarg(__DIR__ . '/bench.php')
        . ' 200 9 --engine=' . escapeshellarg($engine) . ' --format=markdown 2>/dev/null';
    $out = shell_exec($cmd);
    if ($out === null || $out === '') {
        return array();
    }
    $res = array();
    foreach (explode("\n", $out) as $line) {
        // | text-page | ZPTE | v1.19.0 | 4.18 | 0.08 | 0 | 114KB |
        // 版本列接受语义版本 + 编译世代后缀（v1.20.0+g1797081600）；
        // 排除 bench.php markdown 列头与 |---| 分隔行
        if (preg_match('/^\|\s*(\S+)\s*\|\s*\S+\s*\|\s*(v?[\d.]+(?:\+[\w.]+)*)\s*\|\s*([\d.]+)\s*\|\s*([\d.]+)\s*\|/', $line, $m)) {
            $res[$m[1]] = (float) $m[4]; // 渲染中位（列 5）
        }
    }
    return $res;
}

/** 并发吞吐（6 worker × 10s × 2 轮中位） */
function runConcurrent(string $engine): ?float
{
    global $phpFlags;
    $cmd = PHP_BINARY . " {$phpFlags} " . escapeshellarg(__DIR__ . '/concurrency.php')
        . ' --workers=6 --seconds=10 --rounds=2 --engines=' . escapeshellarg($engine)
        . ' --format=json 2>/dev/null';
    $out = shell_exec($cmd);
    $j = json_decode((string) $out, true);
    return is_array($j) && isset($j['engines'][$engine]['throughput_median'])
        ? (float) $j['engines'][$engine]['throughput_median']
        : null;
}

function envFingerprint(): array
{
    return array(
        'php' => PHP_VERSION,
        'os' => PHP_OS_FAMILY . '/' . php_uname('m'),
        'opcache_cli' => (function_exists('opcache_get_status') && opcache_get_status(false) !== false) ? 'on' : 'off',
        'load' => implode('/', array_map(static fn ($v) => round($v, 2), sys_getloadavg())),
        'at' => date('c'),
    );
}

// ── 实测（headline 两引擎 + 并发两引擎）─────────────────────────
echo "bench-gate：复测 headline + 并发（200KB × 9 轮 / 6 worker × 10s × 2 轮）\n";
$measured = array(
    'headline' => array(
        'ZPTE' => runHeadline('ZPTE'),
        'Twig' => runHeadline('Twig'),
    ),
    'concurrent' => array(
        'ZPTE' => runConcurrent('ZPTE'),
        'Twig' => runConcurrent('Twig'),
    ),
);
$fingerprint = envFingerprint();

// 趋势累积：每次实测追加一行 JSONL（results/history.jsonl——跨次/跨提交
// 性能轨迹的机器可读累积层；baselines.json 是门禁锚点，本文件是轨迹）
if (!is_dir(dirname($historyFile))) {
    mkdir(dirname($historyFile), 0777, true);
}
$historyLine = json_encode(array(
    'at' => date('c'),
    'env' => $fingerprint,
    'headline' => array(
        'ZPTE_text-page' => $measured['headline']['ZPTE']['text-page'] ?? null,
        'Twig_text-page' => $measured['headline']['Twig']['text-page'] ?? null,
    ),
    'concurrent' => array(
        'ZPTE' => $measured['concurrent']['ZPTE'],
        'Twig' => $measured['concurrent']['Twig'],
    ),
), JSON_UNESCAPED_UNICODE);
file_put_contents($historyFile, $historyLine . "\n", FILE_APPEND);

if ($record) {
    $payload = array(
        '$schema' => 'php-template-engine-bench/baselines-v1',
        'note' => '回归门禁基线——口径变化（默认形态/世代戳/机器/并发语义）后必须 --record 重录',
        'concurrency_semantics' => 'true-fanout-N-proc（2026-12-09 起；此前 6w 键值为单 worker，见 docs/lessons.md 第 8 课）',
        'recorded_at' => date('c'),
        'environment' => $fingerprint + array('record_note' => '录制负载如实入指纹；安静机复录可得更稳锚点'),
        'headline_render_ms_median_200kb_9r' => array(
            'ZPTE_text-page' => $measured['headline']['ZPTE']['text-page'] ?? null,
            'Twig_text-page' => $measured['headline']['Twig']['text-page'] ?? null,
        ),
        'concurrent_renders_per_sec_6w10s2r' => array(
            'ZPTE' => $measured['concurrent']['ZPTE'],
            'Twig' => $measured['concurrent']['Twig'],
        ),
    );
    file_put_contents($baselineFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    echo "基线已重录 → baselines.json\n";
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

// ── 基线比对 ─────────────────────────────────────────────────────
if (!is_file($baselineFile)) {
    fwrite(STDERR, "baselines.json 不存在——首次使用请 --record 重录基线\n");
    exit(2);
}
$baseline = json_decode((string) file_get_contents($baselineFile), true);
$head = $baseline['headline_render_ms_median_200kb_9r'] ?? array();
$conc = $baseline['concurrent_renders_per_sec_6w10s2r'] ?? array();

$fail = 0;
$warn = 0;
echo "\n── 裁决（回归阈值 {$maxRegression}% / 参照漂移 {$referenceDrift}%）──\n";

// ZPTE headline 三场景逐项（双条件：百分比超限 **且** 绝对差超下限——0.08ms
// 级数值的 ±0.01ms 抖动属正常粒度，不按百分比判死）
$zHead = $measured['headline']['ZPTE'];
foreach (array('text-page', 'data-table', 'deep-nest') as $scenario) {
    $b = $head['ZPTE_text-page'] ?? null; // 基线只录 text-page 作门禁锚点
    $m = $zHead[$scenario] ?? null;
    if ($scenario !== 'text-page' || $b === null || $m === null || $b <= 0) {
        continue;
    }
    $delta = ($m - $b) / $b * 100.0;
    $absDelta = abs($m - $b);
    $verdict = ($delta > $maxRegression && $absDelta > $absMinMs) ? 'FAIL' : 'PASS';
    if ($verdict === 'FAIL') {
        $fail++;
    }
    printf("ZPTE %s 渲染: 基线 %.3f → 实测 %.3f ms（%+.1f%%，绝对 %+.3f）→ %s\n", $scenario, $b, $m, $delta, $absDelta, $verdict);
}

// Twig 参照列（环境漂移检测——不判 FAIL）
$tB = $head['Twig_text-page'] ?? null;
$tM = $measured['headline']['Twig']['text-page'] ?? null;
if ($tB !== null && $tB > 0 && $tM !== null) {
    $delta = ($tM - $tB) / $tB * 100.0;
    $verdict = abs($delta) > $referenceDrift ? 'WARN(环境漂移)' : 'PASS';
    if (abs($delta) > $referenceDrift) {
        $warn++;
    }
    printf("Twig %s 渲染参照: 基线 %.3f → 实测 %.3f ms（%+.1f%%）→ %s\n", 'text-page', $tB, $tM, $delta, $verdict);
}

// ZPTE 并发吞吐
$cB = $conc['ZPTE'] ?? null;
$cM = $measured['concurrent']['ZPTE'] ?? null;
if ($cB !== null && $cB > 0 && $cM !== null) {
    $delta = ($cM - $cB) / $cB * 100.0;
    $verdict = $delta < -$maxRegression ? 'FAIL' : 'PASS';
    if ($verdict === 'FAIL') {
        $fail++;
    }
    printf("ZPTE 并发吞吐: 基线 %.0f → 实测 %.0f 渲染/s（%+.1f%%）→ %s\n", $cB, $cM, $delta, $verdict);
} else {
    echo "并发吞吐: 未测得（跳过）\n";
}

echo "\n裁决: {$fail} FAIL / {$warn} WARN\n";
exit($fail > 0 ? 1 : 0);
