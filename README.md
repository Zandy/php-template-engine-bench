English | [中文](#php-template-engine-bench中文版)

# PHP Template Engine Bench

A fair, reproducible benchmark harness for PHP template engines —
compile & render, production-mode scopes, cross-engine output validation.

Created to measure [ZPTE](https://github.com/Zandy/php-template-engine)
against mainstream engines (Twig / Smarty / Blade), and built to be
extended: add an adapter for your engine and run the same scenarios.

中文文档：见页内下方中文版（本文件双语）

## Engines

| Engine | Version tested | Adapter |
|---|---|---|
| ZPTE | 1.19+ | `src/Engines/ZpteEngine.php` |
| Twig | 3.31.1 | `src/Engines/TwigEngine.php` |
| Smarty | 5.9.1 | `src/Engines/SmartyEngine.php` |
| Blade (illuminate/view) | 13.45.0 | `src/Engines/BladeEngine.php` |

All competitor versions are the latest stable at the time of the run
(verified with `composer outdated` before every published result).

## Scenarios

| Scenario | What it exercises | Render data |
|---|---|---|
| `text-page` | 200KB static-heavy page + simple loop — the "static document" shape | 8 items |
| `data-table` | 200-row product table — auto-escape ON, filter chains, field access | 200 entities |
| `deep-nest` | 3-level nested loops (departments→teams→members→tasks) + inner conditions | 30×4×6×3 tree |
| `real-page` | Real-page shape: nav/article stream/form/footer, escaping ON + special chars + `number_format` | long-body data-driven |
| `fragment-page` | Fragment-cache capability contrast (ZPTE `cache` blocks ×2; competitors render the equivalent template) | 40 sections |
| `inheritance-page` | Template inheritance, same semantics (extends/block: full replace + `parent` + append — each engine's idiom) | base + child template |
| `component-page` | Components/partials (include-with-scope: alert ×2 + list — each engine's idiom) | 2 alerts + 3 items |
| `i18n-page` | i18n capability contrast (ZPTE render-time ICU plural via `trans`; competitors render equivalent pre-resolved labels — the gap is presented honestly) | 6 items, ru CLDR categories |

Every scenario is translated 1:1 into each engine's syntax. The runner
asserts **cross-engine output equality**: after stripping insignificant
whitespace, all four engines must produce byte-identical content for the
same scenario (md5 printed per scenario). A benchmark that only validates
its own output is not a benchmark.

## Results

Latest (v1.20.3 release-grade): [results/2026-12-11-macos-php8.6-v1.20.3.md](results/2026-12-11-macos-php8.6-v1.20.3.md)
Previous release (v1.20.0): [results/2026-12-09-macos-php8.6-v1.20.0.md](results/2026-12-09-macos-php8.6-v1.20.0.md)
Previous matrix (v1.19.0 era): [results/2026-12-06-macos-php8.6.md](results/2026-12-06-macos-php8.6.md)
Large-file supplement (1000KB headline + concurrency):
[results/2026-12-09-macos-php8.6-largefile.md](results/2026-12-09-macos-php8.6-largefile.md)
(macOS Apple Silicon, PHP 8.6.0, **environment matrix: CLI±opcache ×
FPM±opcache**, 2026-12-06)

Headline (200KB × 9 rounds, median, ms; opcache ON = production norm):

| Scenario (opcache on) | ZPTE heredoc | ZPTE nowdoc | ZPTE quote（默认） | ZPTE native | Twig | Smarty | Blade |
|---|---|---|---|---|---|---|---|
| text-page (render) | **0.07** | **0.07** | **0.07** | **0.08** | 0.21 | 0.25 | 0.82 |
| text-page (compile) | **4.10** | 4.10 | 4.92 | 5.68 | 12.75 | 12.86 | 5.55 |
| data-table (render) | **0.10** | **0.10** | **0.10** | **0.10** | 0.33 | 0.21 | 0.21 |
| data-table (compile) | **0.17** | 0.15 | 0.15 | 0.15 | 0.81 | 0.79 | 0.28 |
| deep-nest (render) | 0.15 | 0.15 | 0.15 | **0.14** | 0.83 | 0.69 | 0.23 |
| deep-nest (compile) | **0.14** | 0.14 | 0.12 | 0.14 | 0.75 | 1.26 | 0.30 |

**With opcache on (the production norm), ZPTE wins every scenario in both
compile and render** — text-page render 0.07-0.08ms is ~2.4× faster than
Twig (0.21ms). ZPTE runs in four product-syntax forms (quote = default
since v1.20.0 — concurrent throughput +96% / single-worker 2.2× vs the
previous heredoc default; heredoc/nowdoc/native remain selectable)
rendering byte-identical output.

### Full environment matrix (text-page render, ms)

The two states every include-based engine faces — steady state vs the
2-second post-deploy window:

| Environment | ZPTE heredoc | ZPTE nowdoc | ZPTE quote（默认） | ZPTE native | Twig | Smarty | Blade |
|---|---|---|---|---|---|---|---|
| cli-opcache-off | 0.87 | 0.66 | 0.46 | 0.40 | 0.20 | 0.29 | 1.46 |
| **cli-on-prot0**（steady） | **0.07** | **0.07** | **0.08** | **0.07** | 0.24 | 0.31 | 0.84 |
| cli-on-prot2（window） | 0.91 | 0.66 | 0.42 | 0.38 | 0.21 | 0.28 | 1.44 |
| fpm-opcache-off | 0.84 | 0.66 | 0.47 | 0.40 | 0.20 | 0.29 | 1.50 |
| **fpm-on-prot0**（steady） | **0.08** | **0.08** | **0.08** | **0.08** | 0.22 | 0.27 | 0.86 |
| fpm-on-prot2（window） | 0.88 | 0.64 | 0.44 | 0.40 | 0.24 | 0.27 | 1.47 |

Read: in the steady state (`*-on-prot0`, >99.9% of production time) ZPTE
wins ~2.5×; in the 2s protection window (`*-on-prot2`) or with opcache off,
include-based engines re-compile per render and trail Twig (whose compiled
class persists in memory) — a brief deploy window, not the norm.

data-table / deep-nest renders (steady state): ZPTE leads in every
environment — data-table 0.10-0.13ms (Twig 0.31-0.34), deep-nest
0.14-0.17ms (Twig 0.80-0.83). Full per-scenario × per-environment numbers
in [results/2026-12-06-macos-php8.6.md](results/2026-12-06-macos-php8.6.md).

Interpretation (details in docs/methodology.md):

- **Compile: ZPTE fastest in every scenario and every environment** —
  single-pass streaming codegen (no AST), measured as codegen + artifact
  persist, ~2-4× faster than Twig/Smarty;
- **Render with opcache on (production norm): ZPTE sweeps all three
  scenarios** — text-page 0.07-0.08ms (~2.4× faster than Twig), data-table
  and deep-nest also lead. The artifact's echo execution (~0.07ms
  isolated) is fundamentally faster than Twig's yield+concat path;
- **Render with opcache off: ZPTE recompiles per render (0.34-0.84ms) and
  trails Twig** — but opcache-off is not production-realistic for
  include-based engines; the split is documented, not hidden;
- **Blade renders slowest in most scenarios** — per-render compiled-file
  stat + include overhead.

We deliberately publish the scenario where a competitor wins. A benchmark
where the author's engine wins everything looks rigged; per-scenario
results with explanations are the trustworthy form.

## Reproduce

### Docker (one command, zero setup)

```bash
git clone <bench-repo> && cd php-template-engine-bench
ZPTE_PATH=/path/to/php-template-engine docker compose run --rm bench
```

The image bundles PHP CLI + php-fpm + Apache (mod_proxy_fcgi) + opcache +
composer — the full 6-environment matrix runs inside one container
(FPM envs self-orchestrate on 127.0.0.1, no extra services). `ZPTE_PATH`
points to a ZPTE source checkout with four-form support (the quote/native
forms are dev-branch features); it defaults to a sibling worktree. Build
args: `PHP_VERSION` (default 8.5).

**PHP version support (tested in Docker, cli-on-prot0 / fpm-on-prot0 all pass)**:

| PHP | Build | Run | compile ms | render ms |
|---|---|---|---|---|
| 8.6 | ✓ | ✓ CLI+FPM | 3.7-4.8 | 0.09-0.11 |
| 8.5 | ✓ | ✓ CLI+FPM | 3.6-4.8 | 0.09-0.19 |
| 8.4 | ✓ | ✓ CLI | 3.5-4.6 | 0.08-0.11 |
| 8.3 | ✗ | ✗ | composer.lock pins symfony 8.2 which needs ≥8.4.1 (lock incompatible) |
| 8.1-8.2 | ✗ | ✗ | same — requires lock regeneration with platform php=8.1 |

### Manual

**Prerequisites**: PHP CLI ≥ 8.1 with the opcache extension. The FPM
environments additionally need `php-fpm` and Apache `httpd` with
`mod_proxy_fcgi` (auto-detected; FPM envs are skipped with a notice if
absent — CLI envs still run).

```bash
composer install

# Full environment matrix (6 envs: CLI/FPM × opcache off/on-prot0/on-prot2)
php bin/bench-env.php 200 9

# Single environment / single engine / classic CLI run
php bin/bench-env.php 200 9 --env=cli-on-prot0
php -d opcache.enable_cli=1 bin/bench.php 200 5 --engine=ZPTE --format=markdown
# Aged variant (non-tie freshness — the production shape; rows suffixed ·aged).
# ZPTE freshness scope: strict (default) vs fast — PTB_ZPTE_FRESHNESS_MODE=fast
PTB_ZPTE_FRESHNESS_MODE=fast php -d opcache.enable_cli=1 bin/bench.php 200 5 --engine=ZPTE --aged
# Concurrent throughput + latency percentiles (workers × seconds × rounds;
# workers enforce opcache-on and report P50/P95/P99 + env fingerprint;
# --kb=N scales text-page/real-page, default 100 — sizes are not comparable;
# --scenario=data-table|deep-nest|... switches the scenario, default text-page)
php bin/concurrency.php --workers=6 --seconds=10 --rounds=2 [--kb=1000] [--scenario=deep-nest]
# Performance regression gate vs committed baselines.json (>10% headline
# regression fails the run; Twig reference drift >25% warns on environment drift)
php bin/bench-gate.php
```

- Argument 1: template size KB (default 200); argument 2: rounds (median).
- `--env=` selects environments: `cli-opcache-off`, `cli-on-prot0`,
  `cli-on-prot2`, `fpm-opcache-off`, `fpm-on-prot0`, `fpm-on-prot2`.
- The runner pins all opcache settings explicitly (`opcache.enable`,
  `opcache.enable_cli`, `opcache.file_update_protection`) — results do
  not depend on your php.ini.

**Expected conclusions** (robust across machines; absolute numbers vary
with hardware, the *relative* findings should reproduce):

1. **Steady state (`*-on-prot0`, opcache on + aged artifact)**: ZPTE wins
   every scenario in both compile and render; text-page render ~2-2.5×
   faster than Twig.
2. **Fresh window (`*-on-prot2`) or opcache off**: include-based engines
   (ZPTE/Blade/Smarty) recompile the artifact per render and trail Twig
   (whose compiled class persists in memory) — a 2-second post-deploy
   window, not the steady state.
3. **Compile**: ZPTE is ~2-3× faster than Twig/Smarty in all environments.
4. All engines produce byte-identical output per scenario (md5-enforced).

If your reproduction contradicts any of these, that's a bug in the
benchmark — please open an issue with your `php -v`, OS, and the full
`bench-env.php` output.

## Adding an engine

Implement `PhpTemplateBench\EngineAdapter` (name/version/available/init/
prepare/compile/render/persistArtifact/clearCompiledArtifacts/
setAutoEscape), register it in `bin/bench.php`, and run. The runner
handles isolation, warm-up, medians and output validation.

## Scope contract (short version)

Full rationale: [docs/methodology.md](docs/methodology.md) — pitfalls we
caught on our own numbers: [docs/lessons.md](docs/lessons.md)

1. **Compile** = cold-cache, pure compile (validation + codegen), timed.
   Salt is injected into the source so no round can collide with stale
   artifacts. For ZPTE this excludes the `php -l` lint subprocess that
   its production entry runs (~40ms) — that is a correctness feature,
   not part of "compile";
2. **Render** = steady state: warm compiled artifact (artifact path
   stable across rounds — do NOT salt the render scope: content-hash
   artifact names change per round and defeat the opcode cache,
   which inflated an early draft of this benchmark to 1.74ms),
   opcache enabled, timed. Includes each engine's real production
   overheads (Twig: new Environment per render; Blade: stat per render;
   ZPTE: path-guard chain);
3. **Memory** = peak-delta during compile (documented artifact: the
   process peak watermark only grows — the column shows whether compile
   raised the peak, not absolute usage);
4. Medians (not means), warm-up round excluded, subprocess isolation.

## Limitations

- Single machine (macOS Apple Silicon / PHP 8.6.0) with an environment
  matrix (CLI/FPM × opcache off/on-prot0/on-prot2) — absolute numbers are
  hardware-specific; the *relative* conclusions should reproduce;
- Synthetic templates (if/foreach/output/static + filters + nesting) —
  inheritance/components/i18n scenarios are on the roadmap;
- Render scope includes each engine's real per-render framework overheads
  (documented above) — by design.

## License

MIT — see [LICENSE](LICENSE).

---

---

[English](#php-template-engine-bench) | 中文


# PHP Template Engine Bench（中文版）

一个公平、可复现的 PHP 模板引擎基准测试工具——编译与渲染双口径、
生产模式口径、跨引擎输出一致性校验。

为衡量 [ZPTE](https://github.com/Zandy/php-template-engine) 与主流引擎
（Twig / Smarty / Blade）而生，且设计为可扩展：给你的引擎写一个适配器，
就能跑同样的场景。

English（页内上方英文档）：README.md

## 被测引擎

| 引擎 | 测试时版本 | 适配器 |
|---|---|---|
| ZPTE | 1.19+ | `src/Engines/ZpteEngine.php` |
| Twig | 3.31.1 | `src/Engines/TwigEngine.php` |
| Smarty | 5.9.1 | `src/Engines/SmartyEngine.php` |
| Blade（illuminate/view） | 13.45.0 | `src/Engines/BladeEngine.php` |

竞品均为发布结果时的最新稳定版（每次发布结果前用 `composer outdated`
重新核对）。

## 场景

| 场景 | 锻炼的路径 | 渲染数据 |
|---|---|---|
| `text-page` | 200KB 静态为主页面 + 简单循环——"静态文档"形态 | 8 项 |
| `data-table` | 200 行商品表格——auto_escape 开、过滤器链、字段访问 | 200 个实体 |
| `deep-nest` | 3 层嵌套循环（部门→团队→成员→任务）+ 内嵌条件 | 30×4×6×3 树 |
| `real-page` | 真实页面形态：导航/文章流/表单/页脚，转义开 + 特殊字符 + number_format | 长正文数据驱动 |
| `fragment-page` | 片段缓存能力对比（ZPTE cache 块 ×2；竞对等价常规渲染） | 40 板块 |
| `inheritance-page` | 模板继承同语义（extends/block：全替换 + parent + append，四引擎惯用法） | 基模板 + 子模板 |
| `component-page` | 组件/部件（include 传作用域：alert ×2 + 列表，四引擎惯用法） | 2 告警 + 3 项 |
| `i18n-page` | i18n 能力对比（ZPTE 渲染期 ICU 复数决策 trans 指令；竞对等价预解析标签——能力差异如实呈列） | 6 项，ru CLDR 六类别 |

每个场景 1:1 翻译为各引擎语法。运行器强制**跨引擎输出一致性校验**：
去除空白后，全部引擎（含 ZPTE 四形态）对同一场景必须产出逐字节一致的内容（每场景打印
md5）。只校验自己输出的基准不叫基准。

## 结果

最新（v1.20.3 发布级）：[results 中文版](results/2026-12-11-macos-php8.6-v1.20.3.zh-CN.md)
上一发布（v1.20.0）：[results 中文版](results/2026-12-09-macos-php8.6-v1.20.0.zh-CN.md)
历史矩阵（v1.19.0 口径）：[results 中文版](results/2026-12-06-macos-php8.6.zh-CN.md)
大文件补充快照（1000KB headline + 并发）：[results 中文版](results/2026-12-09-macos-php8.6-largefile.zh-CN.md)
（macOS Apple Silicon、PHP 8.6.0、环境矩阵 CLI/FPM × opcache 关/开-prot0/开-prot2、2026-12-06）

摘要（200KB × 9 轮中位数，单位 ms；opcache 开启 = 生产常态）。ZPTE 以
四产物语法形态参测（quote=默认（v1.20.0 起）、native、
nowdoc、heredoc=BC 可选），四形态
渲染输出逐字节一致：

| 场景（opcache 开启） | ZPTE heredoc | ZPTE nowdoc | ZPTE quote（默认） | ZPTE native | Twig | Smarty | Blade |
|---|---|---|---|---|---|---|---|
| text-page（渲染） | **0.07** | **0.07** | **0.07** | **0.08** | 0.21 | 0.25 | 0.82 |
| text-page（编译） | **4.10** | 4.10 | 4.92 | 5.68 | 12.75 | 12.86 | 5.55 |
| data-table（渲染） | **0.10** | **0.10** | **0.10** | **0.10** | 0.33 | 0.21 | 0.21 |
| data-table（编译） | **0.17** | 0.15 | 0.15 | 0.15 | 0.81 | 0.79 | 0.28 |
| deep-nest（渲染） | 0.15 | 0.15 | 0.15 | **0.14** | 0.83 | 0.69 | 0.23 |
| deep-nest（编译） | **0.14** | 0.14 | 0.12 | 0.14 | 0.75 | 1.26 | 0.30 |

**opcache 开启（生产常态）时，ZPTE 编译与渲染全部场景第一**——
text-page 渲染 0.07-0.08ms，约为 Twig（0.21ms）的 1/2.4。

### 完整环境矩阵（text-page 渲染，ms）

include 型引擎面对的两种状态——稳态 vs 部署后 2 秒窗口：

| 环境 | ZPTE heredoc | ZPTE nowdoc | ZPTE quote（默认） | ZPTE native | Twig | Smarty | Blade |
|---|---|---|---|---|---|---|---|
| cli-opcache-off | 0.87 | 0.66 | 0.46 | 0.40 | 0.20 | 0.29 | 1.46 |
| **cli-on-prot0**（稳态） | **0.07** | **0.07** | **0.08** | **0.07** | 0.24 | 0.31 | 0.84 |
| cli-on-prot2（窗内） | 0.91 | 0.66 | 0.42 | 0.38 | 0.21 | 0.28 | 1.44 |
| fpm-opcache-off | 0.84 | 0.66 | 0.47 | 0.40 | 0.20 | 0.29 | 1.50 |
| **fpm-on-prot0**（稳态） | **0.08** | **0.08** | **0.08** | **0.08** | 0.22 | 0.27 | 0.86 |
| fpm-on-prot2（窗内） | 0.88 | 0.64 | 0.44 | 0.40 | 0.24 | 0.27 | 1.47 |

读法：稳态（`*-on-prot0`，占生产 99.9% 时间）ZPTE 胜约 2.5 倍；
窗内（`*-on-prot2`）或 opcache 关时 include 型引擎每渲染重编译、
落后 Twig（其编译类驻留内存）——短暂部署窗口，非稳态。

data-table / deep-nest 渲染（稳态）：ZPTE 全环境领先——data-table
0.10-0.13ms（Twig 0.31-0.34）、deep-nest 0.14-0.17ms（Twig 0.80-0.83）。
完整分场景 × 分环境数据见
[results 中文版](results/2026-12-06-macos-php8.6.zh-CN.md)。

解读（详见 docs/methodology.zh-CN.md）：

- **编译：全场景 × 全环境最快**——单遍流式 codegen（不构建 AST），
  口径为 codegen + 产物落盘，约为 Twig/Smarty 的 1/2 至 1/4；
- **渲染（opcache 开启）：ZPTE 三场景全制霸**——text-page 0.07-0.08ms
  （约 2.4 倍于 Twig），数据表格与深嵌套同样领先；产物 echo 执行
  （隔离实测 0.07ms）本就快于 Twig 的 yield+拼接路径；
- **渲染（opcache 关闭）：ZPTE 每渲染重编译（0.34-0.84ms）落后于
  Twig**——但 opcache-off 对 include 型引擎非生产常态，差异如实列出；
- **Blade 多数场景渲染最慢**——每渲染编译文件 stat + include 开销。

我们刻意发布了竞品胜出的场景。作者引擎全赢的基准看起来像被操纵的；
分场景结果 + 解释才是可信形态。

## 复现

### Docker（一条命令，零配置）

```bash
git clone <bench-repo> && cd php-template-engine-bench
ZPTE_PATH=/path/to/php-template-engine docker compose run --rm bench
```

镜像内含 PHP CLI + php-fpm + Apache（mod_proxy_fcgi）+ opcache +
composer——完整 6 环境矩阵在单个容器内运行（FPM 环境在容器内
127.0.0.1 自编排，无需额外服务）。`ZPTE_PATH` 指向含四形态支持的
ZPTE 源码（quote/native 为开发分支特性），默认取相邻 worktree。
构建参数：`PHP_VERSION`（默认 8.5）。

**PHP 版本支持（Docker 实测，cli-on-prot0 / fpm-on-prot0 全通）**：

| PHP 版本 | 构建 | 运行 | 编译 ms | 渲染 ms |
|---|---|---|---|---|
| 8.6 | ✓ | ✓ CLI+FPM | 3.7-4.8 | 0.09-0.11 |
| 8.5 | ✓ | ✓ CLI+FPM | 3.6-4.8 | 0.09-0.19 |
| 8.4 | ✓ | ✓ CLI | 3.5-4.6 | 0.08-0.11 |
| 8.3 | ✗ | ✗ | composer.lock 内 symfony 8.2 需 ≥8.4.1（锁不兼容） |
| 8.1-8.2 | ✗ | ✗ | 同上（需以 platform php=8.1 重生成锁才可支持） |

### 手动

**前置依赖**：PHP CLI ≥ 8.1（含 opcache 扩展）。FPM 环境另需
`php-fpm` 与带 `mod_proxy_fcgi` 的 Apache `httpd`（自动探测；缺失时
自动跳过 FPM 环境并提示——CLI 环境照常运行）。

```bash
composer install

# 完整环境矩阵（6 环境：CLI/FPM × opcache 关/开-prot0/开-prot2）
php bin/bench-env.php 200 9

# 单环境 / 单引擎 / 经典 CLI
php bin/bench-env.php 200 9 --env=cli-on-prot0
php -d opcache.enable_cli=1 bin/bench.php 200 5 --engine=ZPTE --format=markdown
# aged 变体（非 tie 新鲜度——生产形态；行尾标注 ·aged）。
# ZPTE freshness 口径：strict（默认）与 fast——PTB_ZPTE_FRESHNESS_MODE=fast
PTB_ZPTE_FRESHNESS_MODE=fast php -d opcache.enable_cli=1 bin/bench.php 200 5 --engine=ZPTE --aged
# 并发吞吐 + 延迟分位数（worker 强制 opcache-on，报 P50/P95/P99 与环境指纹；
# --kb=N 缩放 text-page/real-page 场景尺寸，默认 100——不同尺寸结果不可比；
# --scenario=data-table|deep-nest|... 切换场景，默认 text-page）
php bin/concurrency.php --workers=6 --seconds=10 --rounds=2 [--kb=1000] [--scenario=deep-nest]
# 性能回归门禁（对比入库的 baselines.json；headline 回归 >10% 即失败，
# Twig 参照漂移 >25% 提示环境漂移）
php bin/bench-gate.php
```

- 参数 1：模板大小 KB（默认 200）；参数 2：轮数（报告中位数）。
- `--env=` 选择环境：`cli-opcache-off`、`cli-on-prot0`、`cli-on-prot2`、
  `fpm-opcache-off`、`fpm-on-prot0`、`fpm-on-prot2`。
- 运行器显式固定全部 opcache 参数（`opcache.enable`、`enable_cli`、
  `file_update_protection`）——结果不依赖你的 php.ini。

**预期结论**（跨机器稳健；绝对数值随硬件变，*相对*结论应可复现）：

1. **出窗稳态（`*-on-prot0`）**：ZPTE 编译与渲染全场景第一，
   text-page 渲染约为 Twig 的 1/2~1/2.5；
2. **部署窗内（`*-on-prot2`）或 opcache 关**：include 型引擎
  （ZPTE/Blade/Smarty）每渲染重编译产物、落后 Twig（其编译类驻留
   内存）——这只是 2 秒部署窗口，非稳态；
3. **编译**：全环境 ZPTE 约为 Twig/Smarty 的 1/2~1/3；
4. 全引擎同场景输出逐字节一致（md5 强制校验）。

若你的复现与上述结论矛盾，那是基准的 bug——请带上 `php -v`、操作系统
与 `bench-env.php` 完整输出开 issue。

## 添加引擎

实现 `PhpTemplateBench\EngineAdapter`（name/version/available/init/
prepare/compile/render/persistArtifact/clearCompiledArtifacts/
setAutoEscape），在 `bin/bench.php` 注册，运行。隔离、预热、中位数、
输出校验由运行器统一处理。

## 口径契约（简版）

完整论证：docs/methodology.zh-CN.md——我们在自己的
数字上抓到并修正的测量陷阱：docs/lessons.zh-CN.md

1. **编译** = 冷缓存、纯编译（结构校验 + codegen），计时。salt 注入
   模板源防止轮间残留产物假命中。ZPTE 此口径不含其生产入口的
   `php -l` lint 子进程（~40ms）——那是正确性特性，不属于"编译"；
2. **渲染** = 稳态：编译产物预热（产物路径跨轮稳定——**渲染口径
   不要注入 salt**：内容哈希产物名逐轮变化会击穿 opcode 缓存，
   曾把本基准早期草稿的渲染测成 1.74ms）、opcache 开启、计时。
   含各引擎真实生产开销（Twig：每渲染 new Environment；
   Blade：每渲染 stat 编译文件；ZPTE：路径守护链）；
3. **内存** = 编译期 peak-delta（已注记的方法学伪影：进程峰值水位
   只增不减——该列显示编译是否抬高峰值，非绝对内存用量）；
4. 中位数（非均值），预热轮排除，子进程隔离。

## 局限

- 单机（macOS Apple Silicon / PHP 8.6.0）+ 环境矩阵（CLI/FPM × opcache 关/开-prot0/开-prot2）——绝对数值随硬件变，*相对*结论应可复现；
- 模板为合成形态（if/foreach/输出/静态文本 + 过滤器 + 嵌套）——
  继承/组件/i18n 场景在路线图中；
- 渲染口径含各引擎真实每渲染框架开销（上文已注记）——刻意为之。

## License

MIT — 见 [LICENSE](LICENSE)。
