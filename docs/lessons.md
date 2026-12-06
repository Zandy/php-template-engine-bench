# Lessons: measurement traps we caught on our own numbers

中文版：[lessons.zh-CN.md](lessons.zh-CN.md)

> These errors each produced a published-looking number that was
> wrong. They are kept here unedited because a benchmark that documents
> its own past mistakes is more credible than one that claims to have
> never made any.

## Lesson 1 — Compile "45ms"

**What happened**: The first cross-engine draft measured
ZPTE "compile" via its production entry `outString()` — which runs a
`php -l` syntax-check subprocess (~40ms) on the compiled artifact.
That lint is a ZPTE-exclusive correctness feature; none of the
competitors (Twig `load()`, Blade `compile()`) do it in their compile
scope. The comparison was apples-to-oranges and inflated ZPTE's compile
~10x.

**Detection**: Suspicion triggered by "3x slower than Twig
at compile" plus the fact that ZPTE's own micro-benchmark
(`scripts/benchmark.php`) reported ~3ms for the same template.
Re-measuring with pure `parse()` confirmed 2.9-4.2ms.

**Fix**: Compile scope = pure `parse()` (validation + codegen),
aligned with what Twig `load()` and Blade `compile()` actually do. The
lint subprocess is documented as a production-entry feature, not part
of compile.

## Lesson 2 — Render "1.74ms"

**What happened**: The render rounds re-used the salt
injection from the compile rounds: salt was written into the template
content. ZPTE's artifact filename is content-hash derived, so every
round produced a NEW artifact path — and a NEW file to parse. PHP's
opcode cache keyed by path missed every round, so every timed "render"
re-parsed a fresh 364KB product (~1.1ms) before executing it. Twig was
unaffected: its cache filename derives from the template NAME, so its
path stayed stable and its opcode cache hit every round.

**Detection**: Render cost tracked at ~1.74ms while a direct
`include` of the compiled artifact measured ~0.05-0.36ms; A/B test
(stable path vs salted path) reproduced 1.4ms vs 6.0ms.

**Fix**: persist writes the UNSALTED source (stable artifact
path → opcode cache hits); salt is retained only in the compile scope,
where it is required. Result: ZPTE render 0.11-0.36ms, same league as
Twig/Smarty.

**Why this matters**: The same methodology element
(salt) is mandatory in one scope and forbidden in the other. A benchmark
harness is a set of per-scope contracts, not a single global rule.

## Lesson 3 — "Product execution floor" 1.14-1.25ms

**What happened**: A follow-up decomposition measured the
"pure product execution floor" by including the compiled artifact at
TOP LEVEL of a test script — 1.14-1.25ms, suggesting the compiled
product was inherently slow to execute and that the guard chain was
only 20% of the cost.

**Detection**: The production-equivalent render (include
inside `outString()`'s function scope, opcache on) measured 0.11-0.36ms
total. Top-level includes execute in the GLOBAL symbol table, which
accumulated ~950 unique long variable names (ZPTE's per-loop-instance
bookkeeping variables) across measurement rounds — every variable write
then cost hash lookups in a polluted multi-thousand-entry table.
Production includes run inside a function scope whose symbol table is
fresh per render.

**Fix**: Discard the top-level floor measurement; the
production-equivalent decomposition is guard chain + product execution
within a fresh function scope — which the corrected benchmark now
measures directly (render total ≈ 0.11-0.36ms steady state).

## Lesson 4 — Framework cost & compile scope taken for granted (2026-12-06 methodology audit)

A self-audit of the four-form matrix caught two credibility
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

## Lesson 5 — file_update_protection window: the text-page "loss" was entirely an artifact (2026-12-06)

The benchmark once showed ZPTE *losing* text-page render to Twig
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

## Meta-lesson

Every benchmark scope must answer one question before a number is
published: **"In production, at this exact step, what actually happens?"**
All three errors above came from measuring a different thing than what
production does (development-time lint; cold-opcode path; polluted
global scope) and presenting it as the production behavior. Lesson 4
adds: **every asymmetry claim must be measured, not assumed** — especially
the ones that flatter the author's engine. Lesson 5 adds: **benchmarks
involving opcache must declare and control the file_update_protection
window** — a compile+render-immediately harness sits inside the window
by construction, systematically distorting include-based engines.
