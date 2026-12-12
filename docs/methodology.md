# Methodology

Scope contract for every measured column, with the rationale.
中文版：[methodology.zh-CN.md](methodology.zh-CN.md)

## Compile

Timed cold-cache compile of the template source — structural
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

## Render

Timed steady-state render — the artifact is persisted **once**,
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

### CPU time (energy proxy)

Per-render user+system CPU is sampled per round via `getrusage` deltas
and reported as the **median** — the same estimator as the render
column. (An earlier revision divided the whole window's CPU by N — a
*mean* — which mixed estimators: under right-skewed latency and system
load the mean sits above the median, producing an apparent
"CPU > wall" inversion at 1000KB, root-caused with a per-round probe.
CPU figures from runs before that fix are mean-based and not comparable
to the render column.) Real energy (RAPL) is not measurable on this
hardware; CPU time is the registered proxy.

## Competitor fairness (config audit)

Every competitor runs its documented **fastest production
configuration** — none are run in a slow default we invented:

- Twig: `auto_reload` left at its default (`false` when debug is off —
  Twig's documented production config, i.e. no per-render freshness
  check) + on-disk class cache. Two variants are always reported:
  `Twig` (fresh Environment per render, naive usage) and `Twig-reused`
  (persistent Environment, the real-application form — Twig's fastest).
  Relative-to-Twig columns should be read against **the faster of the
  two** (at 100KB that is Twig-reused; at 1000KB plain Twig).
- Smarty: `compile_check=false` (production), `caching=false` — page
  cache is a *capability* (contrast vs ZPTE fragment cache in
  fragment-page), so throughput comparisons must render every time;
  `escape_html=true` aligned with Twig/ZPTE escaping scopes. Smarty 5
  privatized its compile API, so the compile scope = compile + first
  render together (registered in the adapter docblock).
- Blade: bare `illuminate/view` — the minimal Laravel-grade stack (real
  Laravel adds layers on top, which would only slow it further);
  `{{ }}` always escapes (no toggle — noted honestly); compiled views
  cached, standard `isExpired` mtime check (Blade's own default).

Direction-of-bias note: on the freshness axis the comparison is
**conservative for ZPTE** — Twig/Smarty at their fastest skip freshness
checks entirely, while ZPTE's default `strict` mode performs a cheap
metadata fast-path check per render (the `·aged` row shows the
production steady state without it). ZPTE itself runs stock defaults
(quote form, `strict` freshness) — the opt-in `tpl_freshness_mode=fast`
is never used in headline numbers.

## Concurrency (bin/concurrency.php)

N worker processes per engine per round — true fan-out: each worker is
an independent process with its own adapter and compiled artifact,
simulating an FPM worker pool. Aggregation semantics:

- **Window**: the slowest worker's full lifetime (conservative);
  renders summed across workers → throughput.
- **Percentiles**: per-worker P50/P95/P99 averaged with equal weights
  (approximate pooling — the same approximation level as the
  cross-round pooling).
- **Rounds**: interleaved — each round runs every selected engine once;
  the cross-round median is reported.
- **Validity guards**: workers enforce opcache-on in-process (a worker
  without opcache refuses to publish); cross-engine output equality is
  asserted via whitespace-stripped first-render md5 — exactly this
  document's comparison scope (length is reporting-only).
- **Dimensions**: `--kb` scales text-page/real-page; `--scenario`
  selects the scenario. Size and scenario are part of the environment
  fingerprint — results across sizes/scenarios are **not** comparable.
- **Sanity anchor**: on an idle machine, N workers must raise
  throughput by roughly N×; if they do not, the fan-out is fictional
  (this exact failure occurred and is documented in
  docs/lessons.md Lesson 8).
- **Load sensitivity (empirical, 2026-12-11/12)**: short renders are
  fragile under desktop load, long renders are robust. With the desktop
  actively used (Chrome/remote desktop, load 5–13), 100KB concurrency
  (P50 ~70–100µs) swung heavily — ZPTE 67–78K renders/s across runs,
  single rounds collapsing to 40K — while 1000KB (P50 ~500–700µs) held
  8.7–9.4K across load 2–13 (within a few percent). Practical rules:
  short-render concurrency numbers require an idle machine; ≥500µs-P50
  workloads tolerate desktop load; and if a round's **min collapses to
  well under the median** (e.g. 44K vs 67K), treat that run as
  contaminated rather than reporting its median.

## Environment Matrix

Every scenario runs in **six environments**, all measured (never
extrapolated):

| Env | SAPI | opcache | file_update_protection |
|---|---|---|---|
| cli-opcache-off | CLI | off | — |
| cli-on-prot0 | CLI | on | 0 (aged steady state) |
| cli-on-prot2 | CLI | on | 2 (in-window, PHP default) |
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

## Memory

Peak-delta during the timed compile: `memory_get_peak_usage(true)`
before vs after. Documented artifact: the process peak watermark only
grows — the column shows whether the compile raised the process peak,
NOT absolute memory usage. Engines therefore run in isolated subprocesses.

## Validation

Every scenario is rendered by every engine; after stripping
insignificant whitespace, all outputs must be byte-identical (md5
printed per scenario). Whitespace placement between directives is
engine-defined behavior (Twig eats some newlines; Blade's directive
parser needs newlines between consecutive same-name directives; ZPTE
emits all) — so whitespace-normalized equality is the strongest
cross-engine guarantee that exists.

## Versions

Every published result states the exact competitor versions and
verifies them against the latest available via `composer outdated`.
Never benchmark against stale competitors — an outdated-comparison
error is indistinguishable from a rigged one.
