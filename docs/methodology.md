# Methodology / 方法论

Scope contract for every measured column, with the rationale. 中文对照见
各节后半部分。

## Compile（编译）

**EN**: Timed cold-cache compile of the template source — structural
validation + code generation only. Salt is appended to the source so
rounds cannot collide with stale artifacts (PHP's own file-stat cache
and second-granularity mtime comparisons would otherwise allow false
hits after the runner wipes the compile directory). No lint subprocess,
no rendering, no disk writes for ZPTE (its `parse()` is in-memory
codegen); Twig `load()` / Blade `compile()` persist to their caches by
design — that IS their compile scope.

Per-engine notes:
- ZPTE: `parse()` — structural validation fused with codegen in a
  single streaming pass (v1.17.0 fusion);
- Twig: `Environment::load()` with `ArrayLoader` + disk cache;
- Smarty: `fetch()` on a fresh template name — Smarty 5 privatised its
  compile API, so this scope includes the first render (documented,
  not hidden);
- Blade: `BladeCompiler::compile()`.

**中文**：计时的冷缓存纯编译——只做结构校验 + 代码生成。salt 注入
模板源防止轮间与残留产物假命中（否则 PHP 的文件 stat 缓存与秒级
mtime 比对会在运行器清空编译目录后产生假命中）。ZPTE 无 lint 子进程、
无落盘、无渲染（`parse()` 为内存内 codegen）；Twig `load()` /
Blade `compile()` 按设计落盘到各自缓存——这就是它们的编译口径。

## Render（渲染）

**EN**: Timed steady-state render — warm compiled artifact, stable
artifact path, opcache enabled (production FPM always runs opcache).
Includes each engine's real per-render production overheads:
- ZPTE: the path-guard chain (directory resolution, freshness
  validation, symlink/TOCTOU defenses) — a deliberate security feature;
- Twig: a new `Environment` per render (as our adapter and many real
  applications do);
- Blade: `CompilerEngine` stats the compiled file per render;
- Smarty: `fetch()` with `compile_check=false`.

**Critical pitfall (caught on our own numbers)**: do NOT salt the
render scope. Salt changes the source content → ZPTE's artifact
filename is content-derived → the artifact path changes every round →
PHP's opcode cache misses every render → each "render" re-parses a
fresh 364KB product (~1.1ms). That measured 1.74ms and made ZPTE look
5x slower than Twig. Production reality: template content is stable,
artifact path is stable, opcache hits — corrected render: 0.36ms,
same league as Twig (0.32). Compile scope KEEPS the salt (it must
prevent false compile hits).

**中文**：计时的稳态渲染——编译产物预热、产物路径稳定、opcache
开启（生产 FPM 必开 opcache）。含各引擎真实的每渲染生产开销：
- ZPTE：路径守护链（目录解析、新鲜度校验、符号链接/TOCTOU 防线）
  ——刻意为之的安全特性；
- Twig：每渲染新建 `Environment`（我们的适配器与许多真实应用如此）；
- Blade：`CompilerEngine` 每渲染 stat 编译文件；
- Smarty：`compile_check=false` 的 `fetch()`。

**关键陷阱（在我们自己的数字上抓到）**：渲染口径绝不要注 salt。
salt 改变源内容 → ZPTE 的产物文件名由内容哈希派生 → 产物路径逐轮
变化 → PHP opcode 缓存逐轮 miss → 每次"渲染"都重新解析全新的
364KB 产物（~1.1ms）。这曾测出 1.74ms，使 ZPTE 看起来比 Twig 慢
5 倍。生产现实：模板内容稳定、产物路径稳定、opcache 命中——修正后
渲染 0.36ms，与 Twig 同量级（0.32）。编译口径必须保留 salt（防
编译假命中）。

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
