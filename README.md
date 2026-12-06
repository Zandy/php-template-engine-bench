English | [中文](README.zh-CN.md)

# PHP Template Engine Bench

A fair, reproducible benchmark harness for PHP template engines —
compile & render, production-mode scopes, cross-engine output validation.

Created to measure [ZPTE](https://github.com/Zandy/php-template-engine)
against mainstream engines (Twig / Smarty / Blade), and built to be
extended: add an adapter for your engine and run the same scenarios.

中文文档：[README.zh-CN.md](README.zh-CN.md)

## Engines

| Engine | Version tested | Adapter |
|---|---|---|
| ZPTE | 1.18+ | `src/Engines/ZpteEngine.php` |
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

Every scenario is translated 1:1 into each engine's syntax. The runner
asserts **cross-engine output equality**: after stripping insignificant
whitespace, all four engines must produce byte-identical content for the
same scenario (md5 printed per scenario). A benchmark that only validates
its own output is not a benchmark.

## Results

Latest: [results/2026-12-06-macos-php8.6.md](results/2026-12-06-macos-php8.6.md)
(macOS Apple Silicon, PHP 8.6.0, **environment matrix: CLI±opcache ×
FPM±opcache**, 2026-12-06)

Headline (200KB × 9 rounds, median, ms; opcache ON = production norm):

| Scenario (opcache on) | ZPTE heredoc | ZPTE nowdoc | ZPTE quote | ZPTE native | Twig | Smarty | Blade |
|---|---|---|---|---|---|---|---|
| text-page (render) | **0.07** | **0.07** | **0.07** | **0.08** | 0.21 | 0.25 | 0.82 |
| text-page (compile) | **4.10** | 4.10 | 4.92 | 5.68 | 12.75 | 12.86 | 5.55 |
| data-table (render) | **0.10** | **0.10** | **0.10** | **0.10** | 0.33 | 0.21 | 0.21 |
| data-table (compile) | **0.17** | 0.15 | 0.15 | 0.15 | 0.81 | 0.79 | 0.28 |
| deep-nest (render) | 0.15 | 0.15 | 0.15 | **0.14** | 0.83 | 0.69 | 0.23 |
| deep-nest (compile) | **0.14** | 0.14 | 0.12 | 0.14 | 0.75 | 1.26 | 0.30 |

**With opcache on (the production norm), ZPTE wins every scenario in both
compile and render** — text-page render 0.07-0.08ms is ~2.4× faster than
Twig (0.21ms). ZPTE runs in four product-syntax forms (heredoc = default,
nowdoc, quote, native) rendering byte-identical output.

**Correction**: an earlier revision of this benchmark showed ZPTE *losing*
text-page (0.38ms) — that was a measurement artifact of
`opcache.file_update_protection` (2s), which recompiled the freshly-written
artifact on every render inside the protection window. Production artifacts
are aged past the window and cached, so the real render is ~0.07ms. The
environment matrix (CLI/FPM × opcache on/off) now documents this explicitly.
Details in docs/lessons.md (Lesson 5).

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

```bash
composer install
php -d opcache.enable=1 -d opcache.enable_cli=1 bin/bench.php 200 5
```

- Argument 1: template size in KB (default 200)
- Argument 2: rounds per scope (default 5, median reported)
- `--engine=Twig` to isolate one engine (subprocess isolation is automatic)
- `--format=markdown` for a paste-ready table

Each engine runs in an isolated subprocess (memory-peak measurement
requires it). Output correctness is validated: all engines must produce
identical content per scenario.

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

- Single machine, single environment (macOS / PHP 8.6 / OPcache on) —
  numbers do not transfer to other stacks;
- Synthetic templates (if/foreach/output/static + filters + nesting) —
  inheritance/components/i18n scenarios are on the roadmap;
- Render scope includes each engine's real per-render framework overheads
  (documented above) — by design.

## License

MIT — see [LICENSE](LICENSE).

---

[English](README.md) | 中文

# PHP Template Engine Bench（PHP 模板引擎基准）


一个公平、可复现的 PHP 模板引擎基准测试工具——编译与渲染双口径、
生产模式口径、跨引擎输出一致性校验。

为衡量 [ZPTE](https://github.com/Zandy/php-template-engine) 与主流引擎
（Twig / Smarty / Blade）而生，且设计为可扩展：给你的引擎写一个适配器，
就能跑同样的场景。

英文文档：[README.md](README.md)(README.md)

## 被测引擎

| 引擎 | 测试时版本 | 适配器 |
|---|---|---|
| ZPTE | 1.18+ | `src/Engines/ZpteEngine.php` |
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

每个场景 1:1 翻译为各引擎语法。运行器强制**跨引擎输出一致性校验**：
去除空白后，全部引擎（含 ZPTE 四形态）对同一场景必须产出逐字节一致的内容（每场景打印
md5）。只校验自己输出的基准不叫基准。

## 结果

最新：[results/2026-12-06-macos-php8.6.md](results/2026-12-06-macos-php8.6.md)
（macOS Apple Silicon、PHP 8.6.0 CLI + OPcache、2026-12-06）

摘要（200KB × 9 轮中位数，单位 ms；opcache 开启 = 生产常态）。ZPTE 以
四产物语法形态参测（heredoc=默认/BC、nowdoc、quote、native），四形态
渲染输出逐字节一致：

| 场景（opcache 开启） | ZPTE heredoc | ZPTE nowdoc | ZPTE quote | ZPTE native | Twig | Smarty | Blade |
|---|---|---|---|---|---|---|---|
| text-page（渲染） | **0.07** | **0.07** | **0.07** | **0.08** | 0.21 | 0.25 | 0.82 |
| text-page（编译） | **4.10** | 4.10 | 4.92 | 5.68 | 12.75 | 12.86 | 5.55 |
| data-table（渲染） | **0.10** | **0.10** | **0.10** | **0.10** | 0.33 | 0.21 | 0.21 |
| data-table（编译） | **0.17** | 0.15 | 0.15 | 0.15 | 0.81 | 0.79 | 0.28 |
| deep-nest（渲染） | 0.15 | 0.15 | 0.15 | **0.14** | 0.83 | 0.69 | 0.23 |
| deep-nest（编译） | **0.14** | 0.14 | 0.12 | 0.14 | 0.75 | 1.26 | 0.30 |

**opcache 开启（生产常态）时，ZPTE 编译与渲染全部场景第一**——
text-page 渲染 0.07-0.08ms，约为 Twig（0.21ms）的 1/2.4。

**更正**：本基准此前版本显示 ZPTE text-page **落败**（0.38ms）——那是
`opcache.file_update_protection`（2 秒）造成的测量假象：保护窗内新写的
产物每次渲染被重新编译；生产产物早已出窗被缓存，真实渲染 ~0.07ms。
环境矩阵（CLI/FPM × opcache 开关）已将此显式记录（docs/lessons.md
第 5 课）。

解读（详见 docs/methodology.md）：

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

```bash
composer install
php -d opcache.enable=1 -d opcache.enable_cli=1 bin/bench.php 200 5
```

- 参数 1：模板大小 KB（默认 200）
- 参数 2：每口径轮数（默认 5，报告中位数）
- `--engine=Twig` 单独测一个引擎（自动子进程隔离）
- `--format=markdown` 输出可直接粘贴的表格

每个引擎在独立子进程中运行（内存峰值测量需要）。输出正确性强制校验：
同场景所有引擎必须产出一致内容。

## 添加引擎

实现 `PhpTemplateBench\EngineAdapter`（name/version/available/init/
prepare/compile/render/persistArtifact/clearCompiledArtifacts/
setAutoEscape），在 `bin/bench.php` 注册，运行。隔离、预热、中位数、
输出校验由运行器统一处理。

## 口径契约（简版）

完整论证：[docs/methodology.md](docs/methodology.md)——我们在自己的
数字上抓到并修正的测量陷阱：[docs/lessons.md](docs/lessons.md)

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

- 单机单环境（macOS / PHP 8.6 / OPcache 开）——数字不可外推到其他栈；
- 模板为合成形态（if/foreach/输出/静态文本 + 过滤器 + 嵌套）——
  继承/组件/i18n 场景在路线图中；
- 渲染口径含各引擎真实每渲染框架开销（上文已注记）——刻意为之。

## License

MIT — 见 [LICENSE](LICENSE)。

