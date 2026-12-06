<?php

declare(strict_types=1);

/**
 * FPM 基准端点——在 FPM 进程内运行单引擎全场景，返回 JSON。
 *
 * 用法：GET /bench.php?engine=ZPTE|ZPTE-nowdoc|ZPTE-quote|ZPTE-native|Twig|Twig-reused|Smarty|Blade
 *        &size=200&rounds=9
 *
 * 与 CLI 子进程模式同构（单引擎隔离），但运行在 FPM SAPI 下——
 * opcache SHM 跨请求持久，渲染口径反映生产稳态（产物字节码被缓存，
 * 不同于 CLI 下 include 每渲染重编译的失真）。
 *
 * 引擎源码：PTB_ZPTE_PATH 环境变量（php-fpm 启动时注入）指向开发版
 * Template.php 时优先加载（同 CLI 的 PTB_ZPTE_PATH 语义）。
 */

$ptbLocalEngine = getenv('PTB_ZPTE_PATH');
if ($ptbLocalEngine !== false && $ptbLocalEngine !== '' && is_file($ptbLocalEngine)) {
    require_once $ptbLocalEngine;
}

require dirname(__DIR__) . '/vendor/autoload.php';

use PhpTemplateBench\BenchRunner;
use PhpTemplateBench\Engines\BladeEngine;
use PhpTemplateBench\Engines\SmartyEngine;
use PhpTemplateBench\Engines\TwigEngine;
use PhpTemplateBench\Engines\ZpteEngine;
use PhpTemplateBench\Scenario;

$onlyEngine = isset($_GET['engine']) ? (string) $_GET['engine'] : '';
$sizeKB = isset($_GET['size']) ? max(10, (int) $_GET['size']) : 200;
$rounds = isset($_GET['rounds']) ? max(3, (int) $_GET['rounds']) : 9;

$engines = array(
    new ZpteEngine('heredoc', 'ZPTE'),
    new ZpteEngine('nowdoc', 'ZPTE-nowdoc'),
    new ZpteEngine('quote', 'ZPTE-quote'),
    new ZpteEngine('native', 'ZPTE-native'),
    new TwigEngine(),
    new TwigEngine(true),
    new SmartyEngine(),
    new BladeEngine(),
);

$scenarios = array(
    Scenario::textPage($sizeKB),
    Scenario::dataTable(),
    Scenario::deepNest(),
);

header('Content-Type: application/json');

if ($onlyEngine === '') {
    // 无 engine 参数：返回可用引擎清单（编排器探测用）
    echo json_encode(array(
        'engines' => array_map(static fn ($e) => $e->name(), array_filter($engines, static fn ($e) => $e->available())),
        'sapi' => php_sapi_name(),
        'opcache' => ini_get('opcache.enable'),
    ));
    exit(0);
}

$engine = null;
foreach ($engines as $e) {
    if ($e->name() === $onlyEngine && $e->available()) {
        $engine = $e;
        break;
    }
}
if ($engine === null) {
    http_response_code(404);
    echo json_encode(array('error' => "unknown or unavailable engine: {$onlyEngine}"));
    exit(1);
}

$out = array(
    'engine' => $engine->name(),
    'version' => $engine->version(),
    'sapi' => php_sapi_name(),
    'opcache_enable' => ini_get('opcache.enable'),
    'results' => array(),
);
foreach ($scenarios as $scenario) {
    $r = (new BenchRunner($engine))->run($scenario, $rounds);
    $out['results'][] = array(
        'scenario' => $r->scenario,
        'compileMs' => round($r->compileMs, 4),
        'renderMs' => round($r->renderMs, 4),
        'peakKB' => round($r->peakKB, 1),
        'outBytes' => $r->outBytes,
        'outMd5' => $r->outMd5,
    );
}
echo json_encode($out);
