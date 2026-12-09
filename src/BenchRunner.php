<?php

declare(strict_types=1);

namespace PhpTemplateBench;

/**
 * Per-engine benchmark loop for one scenario.
 *
 * Scope contract (docs/methodology.md):
 *   compile — cold cache (engine clears its own compiled artifacts),
 *             timed; salt appended so rounds cannot collide.
 *   render  — steady state: warm compiled artifact, opcache-friendly
 *             stable artifact path, timed.
 * Both are medians over N rounds inside an isolated subprocess
 * (memory peak requires per-engine process isolation).
 * Cross-engine output equality is asserted via per-scenario output md5.
 */
final class BenchRunner
{
    public function __construct(private readonly EngineAdapter $engine)
    {
    }

    public function run(Scenario $scenario, int $rounds, bool $aged = false): BenchResult
    {
        $engine = $this->engine;
        $tpl = $scenario->templateFor($engine->name());
        $data = $scenario->data;

        $engine->init();
        $engine->setAutoEscape($scenario->autoEscape);
        // 多文件场景（继承/组件）：辅助模板先于主模板写入——loader
        // 编译期解析父模板/部件（Twig prepare 内即 load 子模板）
        $aux = $scenario->auxTemplatesFor($engine->name());
        if ($aux !== array()) {
            $engine->prepareAux($aux);
        }
        $engine->prepare($tpl, $data);

        // Warm round (opcache / disk cache / autoloader)
        $engine->clearCompiledArtifacts();
        $engine->compile($tpl, 'warm');
        $engine->persistArtifact($tpl, $data);
        $engine->render($data);

        if ($aged) {
            // G3 aged 变体（untimed）：模板 mtime 拨旧 1 小时——生产常态
            // （源文件早于最近一次编译），渲染走非 tie 分支（ZPTE D-02；
            // 竞对各自的 mtime 判定同理）。拨旧后补一轮热渲染，计时轮次
            // 起点与普通口径完全一致。
            $engine->ageSource();
            $engine->render($data);
        }

        $compileMs = array();
        $renderMs = array();
        $peakKB = 0;
        $outBytes = 0;
        $outMd5 = '';

        // ── 编译口径：N 轮冷编译（每轮清缓存 + salt 新内容强制重编译）──
        // 运行级唯一盐：FPM 持久 worker 中 PHP 类定义跨请求/跨轮驻留——
        // 固定盐（r0-r8）会让第二次运行命中已定义类（class_exists 短路，
        // 编译测量假 0）。盐含运行唯一成分，每轮强制真重编译
        $runSalt = substr(md5(uniqid('', true)), 0, 8);
        for ($r = 0; $r < $rounds; ++$r) {
            $engine->clearCompiledArtifacts(); // cold-compile scope only

            // peak-delta semantics (documented in methodology.md): the
            // process peak watermark only grows, so the delta shows
            // whether compile raised it — NOT absolute memory usage.
            $peakBefore = memory_get_peak_usage(true);
            $t0 = microtime(true);
            $engine->compile($tpl, 'r' . $r . '_' . $runSalt);
            $compileMs[] = (microtime(true) - $t0) * 1000;
            $peakKB = max($peakKB, (memory_get_peak_usage(true) - $peakBefore) / 1024);
        }

        // ── 渲染口径：一次落盘后 N 次稳态渲染（生产形态）──
        // 关键：产物只写一次，渲染轮不重写——include 型引擎（ZPTE/Blade）
        // 在 opcache 可用的环境（FPM）下，首轮渲染后产物字节码被缓存，
        // 后续轮次命中缓存（生产稳态）；opcache 不可用的环境（CLI）下
        // 每轮仍重编译（CLI 的真实行为）。此前每轮重写产物（新 mtime）
        // 使 opcache 验证失效，渲染口径对 include 型引擎系统性失真。
        // ── CPU 时间口径（能效代理——渲染轮次的用户+内核 CPU 消耗；
        //    真实能耗（RAPL）本硬件不可测，CPU 时间为其可测代理维度。
        //    逐轮采样取**中位数**——与渲染列同估计量。此前用「全窗总 CPU÷N」
        //    的均值口径与渲染中位数混比：右偏分布 + 系统负载下均值被尾部
        //    轮次抬高（1000KB 实测 0.66 vs 中位 0.27 的倒挂即此口径缺陷，
        //    见 docs/methodology.md CPU 口径节）。逐轮 getrusage 增量在
        //    macOS 上具 µs 分辨率（剖析探针验证），采样开销可忽略。
        //    采样窗从 persistArtifact 之后起——编译/落盘 CPU 不计入渲染口径）──
        $engine->persistArtifact($tpl, $data);
        $cpuMs = array();
        $ruDeltaMs = static function (array $a, array $b): float {
            // PHP getrusage 返回扁平点号键（ru_utime.tv_sec 形态，非嵌套数组）
            return (($b['ru_utime.tv_sec'] - $a['ru_utime.tv_sec'])
                + ($b['ru_stime.tv_sec'] - $a['ru_stime.tv_sec'])) * 1000.0
                + (($b['ru_utime.tv_usec'] - $a['ru_utime.tv_usec'])
                + ($b['ru_stime.tv_usec'] - $a['ru_stime.tv_usec'])) / 1000.0;
        };
        for ($r = 0; $r < $rounds; ++$r) {
            $ruA = getrusage();
            $t0 = microtime(true);
            $out = $engine->render($data);
            $renderMs[] = (microtime(true) - $t0) * 1000;
            $cpuMs[] = $ruDeltaMs($ruA, getrusage());
            if ($r === 0) {
                $outBytes = strlen($out);
                // 跨引擎一致性口径：去除所有空白后逐字节比对。
                // 指令间空白的摆放/吞留是各引擎的已定义行为（Twig 吞换行、
                // Blade 因指令解析限制需要换行、ZPTE 全部输出）——内容一致
                // 但空白位置不同属正常，不作为差异。
                $outMd5 = md5(preg_replace('/\s+/', '', $out));
            }
        }
        $cpuPerRenderMs = $rounds > 0 ? self::median($cpuMs) : 0.0;

        return new BenchResult(
            $scenario->name,
            $engine->name(),
            $engine->version(),
            self::median($compileMs),
            self::median($renderMs),
            $peakKB,
            $outBytes,
            $outMd5,
            round($cpuPerRenderMs, 3),
        );
    }

    private static function median(array $xs): float
    {
        sort($xs);
        $n = count($xs);
        return $n % 2 === 1
            ? $xs[($n - 1) / 2]
            : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
    }
}
