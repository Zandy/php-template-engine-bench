# Lessons: measurement traps we caught on our own numbers / 测量陷阱：我们在自己的数字上抓到的错误

> These three errors each produced a published-looking number that was
> wrong. They are kept here unedited because a benchmark that documents
> its own past mistakes is more credible than one that claims to have
> never made any.
>
> 以下三条错误各自产出过一个看似正式的错误数字。原样保留——一个
> 肯公开自己历史错误的基准，比宣称从未犯错的基准更可信。

## Lesson 1 — Compile "45ms"（编译 45ms 失真）

**What happened / 发生了什么**: The first cross-engine draft measured
ZPTE "compile" via its production entry `outString()` — which runs a
`php -l` syntax-check subprocess (~40ms) on the compiled artifact.
That lint is a ZPTE-exclusive correctness feature; none of the
competitors (Twig `load()`, Blade `compile()`) do it in their compile
scope. The comparison was apples-to-oranges and inflated ZPTE's compile
~10x.

**初版跨引擎草稿用生产入口 `outString()` 测 ZPTE"编译"——其中包含对
编译产物执行 `php -l` 语法检查子进程（~40ms）。该 lint 是 ZPTE 独有
的正确性特性，竞品（Twig `load()`、Blade `compile()`）的编译口径都没有
这一步。对比不同种类的东西，ZPTE 编译被夸大约 10 倍。**

**Detection / 如何发现**: Suspicion triggered by "3x slower than Twig
at compile" plus the fact that ZPTE's own micro-benchmark
(`scripts/benchmark.php`) reported ~3ms for the same template.
Re-measuring with pure `parse()` confirmed 2.9-4.2ms.

**怀疑来源**："编译比 Twig 慢 3 倍"与引擎自测基准（同模板 ~3ms）矛盾；
改用纯 `parse()` 复测确认 2.9-4.2ms。

**Fix / 修正**: Compile scope = pure `parse()` (validation + codegen),
aligned with what Twig `load()` and Blade `compile()` actually do. The
lint subprocess is documented as a production-entry feature, not part
of compile.

**修正**：编译口径 = 纯 `parse()`（校验 + codegen），与 Twig `load()`
和 Blade `compile()` 的真实职责对齐。lint 子进程记为生产入口特性，
不属于编译口径。

## Lesson 2 — Render "1.74ms"（渲染 1.74ms 失真）

**What happened / 发生了什么**: The render rounds re-used the salt
injection from the compile rounds: salt was written into the template
content. ZPTE's artifact filename is content-hash derived, so every
round produced a NEW artifact path — and a NEW file to parse. PHP's
opcode cache keyed by path missed every round, so every timed "render"
re-parsed a fresh 364KB product (~1.1ms) before executing it. Twig was
unaffected: its cache filename derives from the template NAME, so its
path stayed stable and its opcode cache hit every round.

**渲染轮沿用了编译轮的 salt 注入：salt 被写进模板内容。ZPTE 的产物
文件名由内容哈希派生，每轮都产生全新的产物路径——也就是每轮都有一个
全新的文件要解析。PHP 的 opcode 缓存按路径命中，逐轮 miss，于是每次
计时的"渲染"都要先重新解析全新的 364KB 产物（~1.1ms）再执行。Twig
不受影响：它的缓存文件名由模板名派生，路径稳定，opcode 逐轮命中。**

**Detection / 如何发现**: Render cost tracked at ~1.74ms while a direct
`include` of the compiled artifact measured ~0.05-0.36ms; A/B test
(stable path vs salted path) reproduced 1.4ms vs 6.0ms.

**发现过程**：渲染开销 ~1.74ms，而直接 `include` 编译产物只要
0.05-0.36ms；A/B 对照（路径稳定 vs 逐轮 salt）复现 1.4ms vs 6.0ms。

**Fix / 修正**: persist writes the UNSALTED source (stable artifact
path → opcode cache hits); salt is retained only in the compile scope,
where it is required. Result: ZPTE render 0.11-0.36ms, same league as
Twig/Smarty.

**修正**：persist 落盘不带 salt（产物路径稳定 → opcode 命中）；salt
只保留在编译口径（那里必须用它）。结果：ZPTE 渲染 0.11-0.36ms，
与 Twig/Smarty 同量级。

**Why this matters / 为什么这条重要**: The same methodology element
(salt) is mandatory in one scope and forbidden in the other. A benchmark
harness is a set of per-scope contracts, not a single global rule.

**这条的意义**：同一个方法论元素（salt）在一个口径是必需的、在另一个
口径是禁止的。基准工具是一组"按口径区分的契约"，不是一条全局规则。

## Lesson 3 — "Product execution floor" 1.14-1.25ms（产物执行下限失真）

**What happened / 发生了什么**: A follow-up decomposition measured the
"pure product execution floor" by including the compiled artifact at
TOP LEVEL of a test script — 1.14-1.25ms, suggesting the compiled
product was inherently slow to execute and that the guard chain was
only 20% of the cost.

**后续分解实验在测试脚本顶层 include 编译产物，测得"纯产物执行"
1.14-1.25ms，据此推断产物执行天生慢、守护链只占 20%。**

**Detection / 如何发现**: The production-equivalent render (include
inside `outString()`'s function scope, opcache on) measured 0.11-0.36ms
total. Top-level includes execute in the GLOBAL symbol table, which
accumulated ~950 unique long variable names (ZPTE's per-loop-instance
bookkeeping variables) across measurement rounds — every variable write
then cost hash lookups in a polluted multi-thousand-entry table.
Production includes run inside a function scope whose symbol table is
fresh per render.

**发现过程**：生产等价渲染（`outString()` 函数作用域内的 include，
opcache 开）总计只要 0.11-0.36ms。顶层 include 在全局符号表执行，
而全局符号表跨测量轮累积了 ~950 个逐循环唯一的较长变量名（引擎的
循环簿记变量）——之后每次变量写入都要在数千条目的污染表里做哈希
查找。生产的 include 运行在函数作用域，符号表每渲染全新。

**Fix / 修正**: Discard the top-level floor measurement; the
production-equivalent decomposition is guard chain + product execution
within a fresh function scope — which the corrected benchmark now
measures directly (render total ≈ 0.11-0.36ms steady state).

**修正**：废弃顶层下限测量；生产等价分解 = 函数作用域内的守护链 +
产物执行——修正后的基准直接测的就是它（稳态渲染总计 0.11-0.36ms）。

## Lesson 4 — 框架成本与编译口径的「想当然」（2026-12-06 方法论审计）

**EN**: A self-audit of the four-form matrix caught two credibility
defects, both from assumptions rather than measurement:

1. **Compile scope asymmetry (favoring ZPTE)**: ZPTE's compile was pure
   in-memory `parse()`, while Twig `load()` / Blade `compile()` persist
   their artifacts to disk by design — ZPTE's compile was understated
   (text-page 3.9→4.1ms, data-table 0.09→0.17ms after adding the write).
   Fix: all compile scopes are now codegen **+ artifact persist**.
2. **"Twig pays ~0.1ms Environment construction per render" (a
   face-saving rationalization)**: measured directly, Environment
   construction is **0.003ms** (1000-run mean), and a persistent-
   Environment control row (Twig-reused) renders identically to fresh
   Twig (0.24 vs 0.25ms). The text-page render gap is the rendering
   path itself (yield-streaming vs echo-into-ob), not framework
   overhead. The earlier note was wrong and is corrected in the README
   and results.

**中文**：对四形态矩阵的自我审计发现两处可信度缺陷，均源于想当然而非
实测：

1. **编译口径不对称（利于 ZPTE）**：ZPTE 编译原为纯内存 `parse()`，
   而 Twig `load()` / Blade `compile()` 按设计落盘——ZPTE 编译被低估
   （补计落盘后 text-page 3.9→4.1ms、data-table 0.09→0.17ms）。修正：
   编译口径统一为 codegen **+ 产物落盘**。
2. **「Twig 每渲染 Environment 构建 ~0.1ms」（一句挽尊式托辞）**：
   实测构建仅 **0.003ms**（千次均值），复用 Environment 对照行
   （Twig-reused）渲染与新建完全相同（0.24 vs 0.25ms）——text-page
   渲染差距是渲染路径本身（yield 流式 vs echo-into-ob），不是框架
   开销。此前注记系误判，已在 README 与结果文档更正。

## Lesson 5 — file_update_protection 窗口：text-page「落败」全是假象（2026-12-06）

**EN**: The benchmark once showed ZPTE *losing* text-page render to Twig
(0.38ms vs 0.24ms), published with an "architectural (yield vs echo)"
rationalization. Layer-by-layer instrumentation revealed the real cause:

- `opcache.file_update_protection` (default **2 seconds**) prevents
  opcache from caching files written within the window. The bench
  compiled the artifact and rendered it *inside* the window, so **every
  render re-compiled the 208KB artifact (~0.3ms)**;
- Production compiles once and renders for hours/days — the artifact is
  long past the window and cached, so the real render is **~0.07ms**;
- Twig is immune: its compiled class is loaded once and stays in memory
  (no per-render include), so the window never bites it;
- Proof: with `file_update_protection=0` (simulating the aged-artifact
  production state), ZPTE text-page render drops 0.34 → **0.07ms** —
  **2.4× faster than Twig**, reversing the published conclusion.

The "yield vs echo architectural gap" explanation was wrong — ZPTE's echo
execution (0.07ms isolated) is actually *faster* than Twig's yield+concat.

**中文**：基准曾显示 ZPTE text-page 渲染**落败** Twig（0.38 vs 0.24ms），
并附会了「yield vs echo 架构差」的解释。逐层插桩后真相是：

- `opcache.file_update_protection`（默认 **2 秒**）不缓存窗口内新写的
  文件——基准在窗内「编译产物 + 立即渲染」，**每次渲染都重新编译
  208KB 产物（~0.3ms）**；
- 生产环境编译一次、长期渲染，产物早已出窗被缓存，真实渲染
  **~0.07ms**；
- Twig 免疫：编译类加载一次驻留内存（不每渲染 include），窗口咬不到它；
- 证据：`file_update_protection=0`（模拟生产出窗稳态）后 ZPTE
  text-page 渲染 0.34 → **0.07ms**，**2.4 倍反超 Twig**，推翻原结论。

「yield vs echo 架构差」的解释是错的——ZPTE 的 echo 执行（隔离实测
0.07ms）其实比 Twig 的 yield+拼接更快。

**教训**：涉及 opcache 的基准必须声明并控制 `file_update_protection`
窗口——「编译+立即渲染」的基准形态天然落在窗内，对 include 型引擎
系统性失真。

## Meta-lesson / 总教训

Every benchmark scope must answer one question before a number is
published: **"In production, at this exact step, what actually happens?"**
All three errors above came from measuring a different thing than what
production does (development-time lint; cold-opcode path; polluted
global scope) and presenting it as the production behavior. Lesson 4
adds: **every asymmetry claim must be measured, not assumed** — especially
the ones that flatter the author's engine.

每个基准口径在发布数字前必须回答一个问题：**"生产环境中，这一步
到底发生什么？"** 上述三次错误都源于测了别的东西（开发期 lint、
冷 opcode 路径、被污染的全局作用域），却当成生产行为发布。第 4 课
补充：**每个不对称性声明都必须实测而非假设**——尤其是那些恰好
美化作者引擎的声明。
