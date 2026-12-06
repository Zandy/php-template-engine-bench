# Methodology / 方法论

Scope contract for every measured column, with the rationale. 中文对照见
各节后半部分。

## Compile（编译）

**EN**: Timed cold-cache compile of the template source — structural
validation + code generation **plus artifact persist** (aligned across
engines: Twig `load()` / Blade `compile()` persist by design, so ZPTE's
scope includes its artifact write too — a methodology-audit fix; ZPTE
previously measured in-memory `parse()` only, understating its compile
cost). Salt is appended to the source so rounds cannot collide with
stale artifacts (PHP's own file-stat cache and second-granularity mtime
comparisons would otherwise allow false hits after the runner wipes the
compile directory). No lint subprocess, no rendering.

Per-engine notes:
- ZPTE: `parse()` + artifact write — structural validation fused with
  codegen in a single streaming pass (v1.17.0 fusion);
- Twig: `Environment::load()` with `ArrayLoader` + disk cache;
- Smarty: `fetch()` on a fresh template name — Smarty 5 privatised its
  compile API (compile and render are interleaved inside `fetch`), so
  this scope includes one render (~2% of its compile total; the
  asymmetry is AGAINST Smarty, documented not hidden);
- Blade: `BladeCompiler::compile()`.

**中文**：计时的冷缓存编译——结构校验 + 代码生成 **+ 产物落盘**（跨引擎
对齐：Twig `load()` / Blade `compile()` 按设计落盘，故 ZPTE 口径同样
计入产物写入——方法论审计修正；此前 ZPTE 只测内存 `parse()`，低估了
自身编译成本）。salt 注入模板源防止轮间与残留产物假命中（否则 PHP 的
文件 stat 缓存与秒级 mtime 比对会在运行器清空编译目录后产生假命中）。
无 lint 子进程、无渲染。

- ZPTE：`parse()` + 产物写入——结构校验与 codegen 单遍流式融合
  （v1.17.0 融合）；
- Twig：`Environment::load()`（ArrayLoader + 磁盘缓存）；
- Smarty：新模板名 `fetch()`——Smarty 5 编译 API 私有化（编译与渲染
  在 fetch 内交织），口径含一次渲染（约占其编译总量 2%，不对称方向
  为不利 Smarty，披露而非隐瞒）；
- Blade：`BladeCompiler::compile()`。

## Render（渲染）

**EN**: Timed steady-state render — the artifact is persisted **once**,
then rendered N rounds (medians reported). Includes each engine's real
per-render production overheads:
- ZPTE: the path-guard chain (directory resolution, freshness
  validation, symlink/TOCTOU defenses) — a deliberate security feature;
- Twig: `Environment::render()` (a `Twig-reused` control row with a
  persistent Environment proves construction cost is negligible, 0.003ms);
- Blade: `CompilerEngine` stats the compiled file per render;
- Smarty: `fetch()` with `compile_check=false`.

The render scope does NOT re-write the artifact between rounds — an
earlier revision re-persisted per round, which (via mtime bumps) defeated
opcache validation and made include-based engines re-compile every
"render". Compile scope KEEPS per-round salt (it must prevent false
compile hits); render scope keeps the artifact stable.

**中文**：计时的稳态渲染——产物**只落盘一次**，随后渲染 N 轮（报中位数）。
含各引擎真实的每渲染生产开销：
- ZPTE：路径守护链（目录解析、新鲜度校验、符号链接/TOCTOU 防线）
  ——刻意为之的安全特性；
- Twig：`Environment::render()`（Twig-reused 对照行证明框架构建成本
  可忽略，0.003ms）；
- Blade：`CompilerEngine` 每渲染 stat 编译文件；
- Smarty：`compile_check=false` 的 `fetch()`。

渲染口径不在轮间重写产物——旧版每轮重写（mtime 变化使 opcache 验证
失效）让 include 型引擎每次"渲染"都在重编译。编译口径保留逐轮 salt
（防编译假命中）；渲染口径保持产物稳定。

## Environment Matrix（环境矩阵）

**EN**: Every scenario runs in **six environments**, all measured (never
extrapolated):

| Env | SAPI | opcache | file_update_protection |
|---|---|---|---|
| cli-opcache-off | CLI | off | — |
| cli-on-prot0 | CLI | on | 0（出窗稳态） |
| cli-on-prot2 | CLI | on | 2（窗内，PHP 默认） |
| fpm-opcache-off | FPM | off | — |
| fpm-on-prot0 | FPM | on | 0 |
| fpm-on-prot2 | FPM | on | 2 |

Why: `opcache.file_update_protection` (default 2s) refuses to cache
files written within the window. A benchmark that compiles an artifact
and immediately renders it sits **inside** the window — include-based
engines (ZPTE/Blade/Smarty) re-compile the artifact on every render.
Production compiles once and renders for hours (artifact long past the
window, cached). `prot0` simulates that aged-artifact steady state;
`prot2` keeps the in-window reality. Twig is immune (its compiled class
is loaded once and stays in memory). All opcache ini settings are pinned
by the runner — results never depend on the host php.ini.

FPM is served via Apache `mod_proxy_fcgi` → `php-fpm` (auto-detected;
FPM envs are skipped with a notice when unavailable — CLI envs still run).

**中文**：每个场景在**六套环境**中各实测一遍（绝不跨环境推算）：
CLI/FPM × opcache 关 / 开-prot0 / 开-prot2。成因：
`opcache.file_update_protection`（默认 2s）不缓存窗内新写文件——
「编译产物 + 立即渲染」的基准形态落在窗内，include 型引擎每次渲染
都重编译产物；生产编译一次渲染数小时（产物早出窗被缓存）。prot0
模拟出窗稳态、prot2 保留窗内真实；Twig 因类驻留内存免疫。全部
opcache 参数由运行器显式固定，不依赖宿主 php.ini。FPM 经 Apache
mod_proxy_fcgi → php-fpm（自动探测，缺失时跳过 FPM 环境并提示）。

## Memory（内存）

**EN**: Peak-delta during the timed compile: `memory_get_peak_usage(true)`
before vs after. Documented artifact: the process peak watermark only
grows — the column shows whether the compile raised the process peak,
NOT absolute memory usage. Engines therefore run in isolated subprocesses.

**中文**：计时编译前后的 `memory_get_peak_usage(true)` 差值。已注记
的伪影：进程峰值水位只增不减——该列显示的是编译是否抬高了进程峰值，
而非绝对内存用量。因此各引擎在隔离子进程中运行。

## Validation（校验）

**EN**: Every scenario is rendered by every engine; after stripping
insignificant whitespace, all outputs must be byte-identical (md5
printed per scenario). Whitespace placement between directives is
engine-defined behavior (Twig eats some newlines; Blade's directive
parser needs newlines between consecutive same-name directives; ZPTE
emits all) — so whitespace-normalized equality is the strongest
cross-engine guarantee that exists.

**中文**：每个场景由所有引擎渲染；去除无意义空白后，所有输出必须
逐字节一致（每场景打印 md5）。指令间空白的摆放/吞留是各引擎的
已定义行为（Twig 会吞部分换行；Blade 的指令解析需要连续同名指令间
有换行；ZPTE 全部输出）——因此"空白归一化后一致"是跨引擎可用的
最强一致性保证。

## Versions（版本）

**EN**: Every published result states the exact competitor versions and
verifies them against the latest available via `composer outdated`.
Never benchmark against stale competitors — an outdated-comparison
error is indistinguishable from a rigged one.

**中文**：每次发布结果都注明竞品确切版本，并用 `composer outdated`
核对是否为最新。绝不对着旧版本竞品跑分——过时对比与作弊不可区分。
