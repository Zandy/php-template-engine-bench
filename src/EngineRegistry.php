<?php

declare(strict_types=1);

namespace PhpTemplateBench;

use PhpTemplateBench\Engines\BladeEngine;
use PhpTemplateBench\Engines\SmartyEngine;
use PhpTemplateBench\Engines\TwigEngine;
use PhpTemplateBench\Engines\ZpteEngine;

/**
 * 引擎注册表——CLI（bin/bench.php）与 FPM 端点（public/bench.php）的
 * 唯一事实源。历史上两端各自维护列表，端点漂移（heredoc 默认旧形态 +
 * 缺 ZPTE-heredoc——v1.20.0 正式测量批次咬出）——注册表收敛单点。
 */
final class EngineRegistry
{
    /** @return array<EngineAdapter>  canonical engine list（顺序即报告列序） */
    public static function all(): array
    {
        return array(
            // ZPTE 四产物语法形态（v1.20.0 起默认 quote；headline ZPTE 列 = quote）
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
    }
}
