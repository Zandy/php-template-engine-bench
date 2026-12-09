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

## Lesson 6 — Estimator mixing: the CPU column "inversion" (2026-12-09)

The CPU-per-render column once reported values *above* the wall-time
median (0.66ms CPU vs 0.27ms render at 1000KB text-page) — an
apparent physics violation that we registered as "suspect the
measurement first" and profiled with a per-round probe.

**Root cause**: the column divided the whole sampling window's CPU by
N — a **mean** — while the render column reports a **median**. Mixing
estimators is silent: latency is right-skewed, and under system load
the tail rounds inflate the mean far above the median. Per-round probe
showed CPU ≈ wall round-by-round (0.375–0.52ms), exactly as a
single-threaded process must behave.

**Fix**: sample per-round `getrusage` deltas and report the median —
same estimator as the render column. After the fix the CPU column
tracks render medians tightly (0.300 vs 0.30).

**Rule**: columns in one table must share estimators unless the
difference is stated. "CPU > wall" on one thread is never real — it is
always the measurement.

## Lesson 7 — Column headers and assertion scope (2026-12-09)

Two defects with one root: **outputs were produced faster than their
semantics were pinned down**.

- `bench.php --format=markdown` printed bare data rows with no column
  header. An interim summary then misread the real-page row's compile
  column as render ("ZPTE 0.16ms, 4.8–21.7× lead") and propagated it.
  The column header was added; the misread is registered in the
  2026-12-09 snapshot.
- `concurrency.php` cross-engine equivalence asserted **raw-byte** md5
  equality. That口径 only holds for directive-free scenarios; with
  directives, whitespace placement is each engine's *defined behavior*
  (Twig swallows newlines around block tags), so raw equality fails even
  when outputs are correct — the assertion would have false-failed the
  moment a second scenario was added. Aligned to the documented
  whitespace-stripped口径; length left as reporting-only.

**Rule**: any machine-readable or human-copied table gets headers at
the point of production, not at the point of first misreading; and a
consistency assertion must reuse the exact comparison口径 the
methodology documents — never a stricter one invented locally.

## Lesson 8 — `--workers` was a label, not a measurement (2026-12-09)

The productized concurrency tool accepted `--workers=6`, printed
"workers=6 × 10s × 2 rounds" in its environment fingerprint, recorded
gate baselines under a `6w10s2r` key, and published a snapshot table
headed "6 workers × 10s × 2 rounds" — while spawning exactly **one**
process per engine per round. Every "6-worker" number from that revision
was a single-worker measurement wearing a 6-worker label.

**Detection**: a routine gap-check asked "does the throughput match N
parallel workers?" Single-worker theory (1000/P50µs) reproduced the
published numbers exactly; `ps` during a run showed one worker process;
the old probe's fan-out loop was absent from the productized rewrite.

**Damage containment**: relative ratios survived — every engine was
handicapped equally, so comparisons stayed fair. What was wrong: the
absolute numbers, the dimension label, and every downstream artifact
that repeated them (gate baseline key, snapshot table, CI smoke label).

**Fix**: real fan-out (N processes per engine per round, shared
deadline, conservative window = slowest worker's lifetime, renders
summed), then full re-measurement of both snapshot tables and the gate
baselines. The re-measured 100KB lead (1.22×) also *matched the
independent review-probe conclusion* (1.15–1.25×) — cross-validation
that had been invisible while the tool under-counted.

**Rule**: **a parameter must be traced from CLI parsing to the
measurement path; the label and the implementation are audited
separately.** Any parameter that only appears in output strings is a
bug by construction. Sanity anchor: N workers must move throughput by
roughly N× on an idle machine — if it doesn't, the fan-out is fictional.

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
Lesson 6 adds: **columns sharing a table share an estimator** — "CPU >
wall" on one thread is never real, it is always the measurement.
Lesson 7 adds: **tables get headers where they are produced, and
assertions reuse the methodology's comparison scope exactly** — never a
locally invented stricter one. Lesson 8 adds: **trace every parameter
from CLI parsing to the measurement path** — a flag that only appears in
output strings is a bug by construction, and N workers must move
throughput ~N× on an idle machine or the fan-out is fictional.
