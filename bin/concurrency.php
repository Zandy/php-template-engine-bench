<?php

declare(strict_types=1);

/**
 * 并发吞吐与延迟分位数基准（G3 探针产品化）
 *
 * 形态：N worker 进程（模拟 FPM worker，各自独立适配器与编译产物），
 * 渲染同一场景至截止时间；R 轮交错执行（每轮全引擎各跑一遍），
 * 跨轮取吞吐中位数并报告离散度；worker 逐渲染采样延迟（µs），
 * 汇聚 P50/P95/P99 分位数。
 *
 * 测量有效性保障（2026-12-08 并发复核批次引入）：
 *   - worker 强制透传 opcache 参数并在进程内断言
 *     opcache_get_status()——无 opcache 拒绝出数（防"每渲染重编译"
 *     假环境污染，见 docs/specs/2026-12-08-concurrent-codegen-design.md）；
 *   - 首渲染输出 md5/长度上报——父进程核对各引擎输出等价；
 *   - worker 自报真实渲染窗口（elapsed µs），父进程按真实窗口算吞吐；
 *   - 环境指纹（PHP/OS/opcache/JIT/负载）随结果输出。
 *
 * 用法：
 *   php bin/concurrency.php [--workers=6] [--seconds=10] [--rounds=2]
 *       [--engines=ZPTE,Twig,Twig-reused,Smarty,Blade]
 *       [--kb=100] [--scenario=text-page|data-table|deep-nest|real-page|fragment-page|inheritance-page|component-page|i18n-page]
 *       [--jit=off|tracing] [--dev=/path/to/Template.php]
 *       [--format=markdown|json]
 *
 * --kb=N：text-page / real-page 场景模板尺寸（KB，默认 100）——场景尺寸
 * 纳入环境指纹，不同 kb 的结果不可比；其余场景为固定尺寸。
 * --scenario：场景选择（默认 text-page）——并发维度的复杂逻辑场景
 * （data-table / deep-nest）覆盖入口。
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅支持 CLI\n");
    exit(2);
}

$benchRoot = dirname(__DIR__);

// ── 参数解析 ─────────────────────────────────────────────────────
$workers = 6;
$seconds = 10;
$rounds = 2;
$kb = 100;
$scenarioSel = 'text-page';
$jit = 'off';
$enginesSel = 'ZPTE,Twig,Twig-reused,Smarty,Blade';
$devEnginePath = '-';
$format = 'markdown';

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--workers=(\d+)$/', $arg, $m)) {
        $workers = max(1, (int) $m[1]);
    } elseif (preg_match('/^--seconds=(\d+)$/', $arg, $m)) {
        $seconds = max(3, (int) $m[1]);
    } elseif (preg_match('/^--rounds=(\d+)$/', $arg, $m)) {
        $rounds = max(1, (int) $m[1]);
    } elseif (preg_match('/^--kb=(\d+)$/', $arg, $m)) {
        $kb = max(20, (int) $m[1]);
    } elseif (preg_match('/^--scenario=(.+)$/', $arg, $m)) {
        $scenarioSel = $m[1];
    } elseif (preg_match('/^--jit=(off|tracing|function)$/', $arg, $m)) {
        $jit = $m[1];
    } elseif (preg_match('/^--engines=(.+)$/', $arg, $m)) {
        $enginesSel = $m[1];
    } elseif (preg_match('/^--dev=(.+)$/', $arg, $m)) {
        $devEnginePath = $m[1];
    } elseif (preg_match('/^--format=(markdown|json)$/', $arg, $m)) {
        $format = $m[1];
    }
}

// ── 环境指纹（随结果输出——环境变化时数字不可比，必须可见）────────
$opcacheOn = function_exists('opcache_get_status') && opcache_get_status(false) !== false;
$fingerprint = array(
    'php' => PHP_VERSION,
    'os' => PHP_OS_FAMILY . '/' . php_uname('m'),
    'opcache' => $opcacheOn ? 'on' : 'OFF',
    'jit' => $jit,
    'scenario' => $scenarioSel,
    'kb' => $kb,
    'load' => implode('/', array_map(static fn ($v) => round($v, 2), sys_getloadavg())),
    'at' => date('c'),
);

// 场景名校验（worker match 的 default 兜底前的显式拒绝，防拼写静默落默认）
$knownScenarios = array('text-page', 'data-table', 'deep-nest', 'real-page', 'fragment-page', 'inheritance-page', 'component-page', 'i18n-page');
if (!in_array($scenarioSel, $knownScenarios, true)) {
    fwrite(STDERR, "未知场景: {$scenarioSel}（可选: " . implode(', ', $knownScenarios) . "）\n");
    exit(2);
}

// ── worker 脚本（子进程独立加载引擎与适配器）────────────────────
$workerFile = sys_get_temp_dir() . '/pte_concurrency_worker.php';
file_put_contents($workerFile, <<<'WORKER'
<?php
error_reporting(E_ALL & ~E_DEPRECATED);
$benchRoot = $argv[1]; $engineName = $argv[2]; $deadlineUs = (float)$argv[3];
$devPath = $argv[4];
// argv[5]/argv[6] 为历史遗留占位（早期设计的 mode/report 概念从未实现，
// 第四轮查漏补缺按第 8 课规则清理：协议位保留、传 '-'，不再假赋值）
$kb = max(20, (int)($argv[8] ?? 100)); // 场景尺寸（KB），父进程 --kb 透传
$scenarioName = (string)($argv[9] ?? 'text-page'); // 场景名，父进程 --scenario 透传
// 测量有效性断言：无 opcache 的 worker 拒绝出数（防每渲染重编译假环境）
if (!function_exists('opcache_get_status') || opcache_get_status(false) === false) {
    fwrite(STDERR, "worker opcache 未启用——拒绝出数\n");
    exit(2);
}
if ($devPath !== '-') { require $devPath; } // dev 引擎先加载（classmap 自动加载随即跳过）
require $benchRoot . '/vendor/autoload.php';
use PhpTemplateBench\Scenario;
use PhpTemplateBench\Engines\ZpteEngine;
use PhpTemplateBench\Engines\TwigEngine;
use PhpTemplateBench\Engines\SmartyEngine;
use PhpTemplateBench\Engines\BladeEngine;

$map = array(
    'ZPTE' => static fn () => new ZpteEngine('quote', 'ZPTE'),           // v1.20.0 默认形态
    'ZPTE-heredoc' => static fn () => new ZpteEngine('heredoc', 'ZPTE-heredoc'),
    'ZPTE-quote' => static fn () => new ZpteEngine('quote', 'ZPTE-quote'),
    'ZPTE-nowdoc' => static fn () => new ZpteEngine('nowdoc', 'ZPTE-nowdoc'),
    'ZPTE-native' => static fn () => new ZpteEngine('native', 'ZPTE-native'),
    'Twig' => static fn () => new TwigEngine(),
    'Twig-reused' => static fn () => new TwigEngine(true),
    'Smarty' => static fn () => new SmartyEngine(),
    'Blade' => static fn () => new BladeEngine(),
);
if (!isset($map[$engineName])) {
    fwrite(STDERR, "未知引擎: {$engineName}\n");
    exit(2);
}
$engine = $map[$engineName]();
// 与 bench.php / methodology 的跨引擎一致性口径对齐：**去空白后**比对
// （指令间空白的摆放/吞留是各引擎的已定义行为——Twig 吞换行等）；
// 原始字节比对仅对无指令场景成立，带指令场景必误报
$sc = match ($scenarioName) {
    'data-table' => Scenario::dataTable(),
    'deep-nest' => Scenario::deepNest(),
    'real-page' => Scenario::realPage($kb),
    'fragment-page' => Scenario::fragmentPage(),
    'inheritance-page' => Scenario::inheritancePage(),
    'component-page' => Scenario::componentPage(),
    'i18n-page' => Scenario::i18nPage(),
    default => Scenario::textPage($kb),
};
$tpl = $sc->templateFor($engine->name());
$data = $sc->data;
$engine->init();
$engine->setAutoEscape($sc->autoEscape);
$aux = $sc->auxTemplatesFor($engine->name());
if ($aux !== array()) {
    $engine->prepareAux($aux); // 继承/组件场景：基模板先于子模板写入
}
$engine->prepare($tpl, $data);
$engine->persistArtifact($tpl, $data);
$engine->render($data); // 预热（编译产物就绪，计时窗从渲染开始）

$firstMd5 = md5(preg_replace('/\s+/', '', $engine->render($data)));
$GLOBALS['a'] = true;
// items 仅为 text-page 场景的数据键——其余场景（data-table 等）无此键，
// isset 守卫防 Undefined array key（--scenario 扩展咬出）
if (isset($data['items'])) {
    $GLOBALS['items'] = $data['items'];
}

if (!function_exists("opcache_get_status") || opcache_get_status(false) === false) {
    fwrite(STDERR, "worker opcache 未启用——拒绝出数（防每渲染重编译假环境）\n");
    exit(2);
}
$samples = array();
$cap = 2000; // 蓄水池采样容量——分位数足够，内存有界
$n = 0;
$startUs = (float) $argv[7]; // 由父进程传入的真实窗口起点（微秒）
while (microtime(true) < $deadlineUs) {
    $t0 = hrtime(true);
    $out = $engine->render($data);
    $lat = (hrtime(true) - $t0) / 1000.0;
    if ($n < $cap) {
        $samples[] = $lat;
    } elseif (mt_rand(1, $n) <= $cap) {
        $samples[mt_rand(0, $cap - 1)] = $lat; // 蓄水池替换
    }
    if ($n === 0 && strlen($out) < 100) {
        fwrite(STDERR, "输出过短（" . strlen($out) . "B）——疑似渲染异常\n");
        exit(3);
    }
    $n++;
}
$elapsedUs = (microtime(true) * 1e6) - $startUs;
sort($samples);
$pick = static function (float $p) use ($samples): float {
    $idx = (int) max(0, min(count($samples) - 1, (int) round(count($samples) * $p)));
    return round($samples[$idx], 1);
};
echo json_encode(array(
    'renders' => $n,
    'elapsed_us' => (int) round($elapsedUs),
    'firstMd5' => $firstMd5,
    'firstLen' => strlen($out),
    'p50' => $pick(0.50),
    'p95' => $pick(0.95),
    'p99' => $pick(0.99),
)), "\n";
WORKER);

// ── 轮次执行（交错：每轮全引擎各跑一遍；每引擎真 fan-out N worker——
// 各 worker 独立进程/适配器/编译产物，模拟 FPM worker 池）────────
// 教训登记：产品化初版在此只 spawn 单进程、--workers 被静默忽略
// （全部「6 worker」数字实为单 worker，第三轮查漏补缺咬出）——
// 参数必须作用于测量路径，label 与实现分开核查。
$engineNames = array_filter(array_map('trim', explode(',', $enginesSel)));
$perEngine = array(); // engine => array(round => array(renders, elapsed_us, p50, p95, p99))
$firstChecks = array();

// 大模板场景提高 worker 内存上限（Blade 1000KB 编译峰值超 512M）
$memLimit = $kb >= 500 ? '1024M' : '512M';

for ($round = 1; $round <= $rounds; $round++) {
    foreach ($engineNames as $engineName) {
        $startUs = microtime(true) * 1e6;
        // deadline 以「秒」传给 worker——worker 内 while 与 microtime(true)
        // （秒）同单位比较；此前误传微秒（1.797e15 vs 1.797e9）导致死循环
        //（v1.20.0 并发批次实施中的教训，见 bin/concurrency.php 头注释）
        $deadlineSec = microtime(true) + $seconds + 2.0;

        // ── fan-out：N worker 并发 spawn，同 deadline 同起点 ──
        $procs = array();
        $pipes = array();
        for ($w = 0; $w < $workers; ++$w) {
            $p = proc_open(
                PHP_BINARY . ' -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d memory_limit=' . $memLimit
                    . ($jit !== 'off' ? ' -d opcache.jit=' . escapeshellarg($jit) . ' -d opcache.jit_buffer_size=64M' : '')
                    . ' ' . escapeshellarg($workerFile) . ' ' . escapeshellarg($benchRoot) . ' '
                    . escapeshellarg($engineName) . ' ' . escapeshellarg((string) $deadlineSec) . ' '
                    . escapeshellarg($devEnginePath) . ' '
                    . escapeshellarg('-') . ' ' // argv[5] 占位：mode 概念未实现（第四轮清理）
                    . escapeshellarg('-') . ' ' // argv[6] 占位：report 文件概念未实现
                    . escapeshellarg((string) round($startUs, 0)) . ' '
                    . escapeshellarg((string) $kb) . ' '
                    . escapeshellarg($scenarioSel) . ' 2>/dev/null',
                array(1 => array('pipe', 'w')),
                $pipes[$w]
            );
            if (!is_resource($p)) {
                fwrite(STDERR, "worker 启动失败: {$engineName} round{$round} worker{$w}\n");
                exit(2);
            }
            $procs[$w] = $p;
        }

        // ── 收割：任一出错即整轮失败（拒绝出数）──
        $workerRows = array();
        foreach ($procs as $w => $p) {
            $out = trim((string) stream_get_contents($pipes[$w][1]));
            fclose($pipes[$w][1]);
            $code = proc_close($p);
            $r = json_decode($out, true);
            if ($code !== 0 || !is_array($r) || !isset($r['renders'])) {
                fwrite(STDERR, "worker 异常: {$engineName} round{$round} worker{$w} exit={$code} out=" . substr($out, 0, 200) . "\n");
                exit(2);
            }
            $workerRows[$w] = $r;
        }

        // ── 聚合：吞吐 = Σrenders / 窗（窗取最慢 worker 全生命周期，保守
        //    口径）；分位数 = 各 worker 同分位均值（等权近似池化，与各轮
        //    间池化同一近似级）────────────────────────────────────
        $rendersSum = 0;
        $windowUs = 0;
        $p50 = 0.0;
        $p95 = 0.0;
        $p99 = 0.0;
        foreach ($workerRows as $r) {
            $rendersSum += (int) $r['renders'];
            $windowUs = max($windowUs, (int) $r['elapsed_us']);
            $p50 += (float) $r['p50'];
            $p95 += (float) $r['p95'];
            $p99 += (float) $r['p99'];
        }
        $cnt = count($workerRows);
        $r0 = $workerRows[0];
        $perEngine[$engineName][$round] = array(
            'renders' => $rendersSum,
            'elapsed_us' => $windowUs,
            'p50' => $p50 / $cnt,
            'p95' => $p95 / $cnt,
            'p99' => $p99 / $cnt,
            'firstMd5' => (string) $r0['firstMd5'],
            'firstLen' => (int) $r0['firstLen'],
        );
        $firstChecks[$engineName] = array((string) $r0['firstMd5'], (int) $r0['firstLen']);
    }
}

// ── 跨引擎输出等价断言（收而必比——bench.php「只打印不比对」同源教训：
// Blade 陈旧视图类缺陷正是靠此断言咬出。口径 = **去空白后** md5（与
// methodology 一致）；长度不作断言——指令空白吞留是定义行为，各家
// 输出长度本可不同）──────────────────────────────────────────────
$refName = null;
foreach ($firstChecks as $name => $check) {
    if ($refName === null) {
        $refName = $name;
        continue;
    }
    if ($check[0] !== $firstChecks[$refName][0]) {
        fwrite(STDERR, sprintf(
            "跨引擎输出不一致: %s md5=%s vs %s md5=%s —— 拒绝出数\n",
            $name,
            $check[0],
            $refName,
            $firstChecks[$refName][0]
        ));
        exit(3);
    }
}

// ── 聚合 ─────────────────────────────────────────────────────────
$summary = array();
foreach ($perEngine as $engineName => $roundsData) {
    $tps = array();
    foreach ($roundsData as $rd) {
        $tps[] = $rd['renders'] / ($rd['elapsed_us'] / 1e6);
    }
    sort($tps);
    $median = $tps[intdiv(count($tps), 2)];
    // 池化分位数：各轮样本量接近，取各轮同分位的均值（近似池化）
    $p50 = 0.0;
    $p95 = 0.0;
    $p99 = 0.0;
    foreach ($roundsData as $rd) {
        $p50 += $rd['p50'];
        $p95 += $rd['p95'];
        $p99 += $rd['p99'];
    }
    $cnt = count($roundsData);
    $summary[$engineName] = array(
        'throughput_median' => round($median, 0),
        'throughput_min' => round(min($tps), 0),
        'throughput_max' => round(max($tps), 0),
        'p50_us' => round($p50 / $cnt, 1),
        'p95_us' => round($p95 / $cnt, 1),
        'p99_us' => round($p99 / $cnt, 1),
    );
}

// ── 输出 ─────────────────────────────────────────────────────────
if ($format === 'json') {
    echo json_encode(array(
        'fingerprint' => $fingerprint,
        'workers' => $workers,
        'seconds' => $seconds,
        'rounds' => $rounds,
        'kb' => $kb,
        'scenario' => $scenarioSel,
        'output_md5' => $firstChecks[$refName][0],
        'output_len' => $firstChecks[$refName][1],
        'relative_base' => isset($relBase) ? $relBase : 'Twig',
        'engines' => $summary,
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

echo "═══ 并发吞吐基准（环境指纹）═══\n";
$kbLabel = in_array($scenarioSel, array('text-page', 'real-page'), true) ? " {$kb}KB" : '（固定尺寸）';
echo 'PHP ' . $fingerprint['php'] . ' | ' . $fingerprint['os'] . ' | opcache ' . $fingerprint['opcache']
    . ' | JIT ' . $fingerprint['jit'] . ' | 场景 ' . $scenarioSel . $kbLabel . ' | load ' . $fingerprint['load'] . "\n";
echo "workers={$workers} × {$seconds}s × {$rounds} 轮（跨轮取中位）\n\n";
printf("%-14s %12s %12s %12s %10s %10s %10s\n", '引擎', '吞吐(中位)', '最小', '最大', 'P50µs', 'P95µs', 'P99µs');
foreach ($summary as $name => $s) {
    printf("%-14s %12s %12s %12s %10.1f %10.1f %10.1f\n",
        $name,
        number_format($s['throughput_median']),
        number_format($s['throughput_min']),
        number_format($s['throughput_max']),
        $s['p50_us'],
        $s['p95_us'],
        $s['p99_us']
    );
}
// 相对基准：两 Twig 变体**同时在场时取吞吐更快者**（methodology：相对列按
// 最快竞对形态解读）。此前 rewrite 按候选顺序取首个在场者——Twig 更快时
// 仍标 Twig-reused（v1.20.3 批次咬出）。集合内无 Twig 变体时退化为集合
// 内吞吐最高者。
$relBase = null;
$best = -1.0;
foreach (array('Twig-reused', 'Twig') as $cand) {
    if (isset($summary[$cand]) && (float) $summary[$cand]['throughput_median'] > $best) {
        $best = (float) $summary[$cand]['throughput_median'];
        $relBase = $cand;
    }
}
if ($relBase !== null) {
    echo "\n（吞吐单位：渲染/s；相对 Twig 最快形态「{$relBase}」：";
} else {
    foreach ($summary as $name => $s) {
        if ($relBase === null || $s['throughput_median'] > $summary[$relBase]['throughput_median']) {
            $relBase = $name;
        }
    }
    echo "\n（吞吐单位：渲染/s；相对集合内最快「{$relBase}」：";
}
echo implode(', ', array_map(
    static fn ($name, $s) => $name . ' ' . round($s['throughput_median'] / max(1, $summary[$relBase]['throughput_median']), 2) . '×',
    array_keys($summary),
    $summary
)), "）\n";
echo '跨引擎输出等价: md5=' . $firstChecks[$refName][0] . '（' . number_format($firstChecks[$refName][1]) . "B）\n";
