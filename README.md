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
(macOS Apple Silicon, PHP 8.6.0 CLI + OPcache, 2026-12-06)

Summary (200KB × 5 rounds, median, ms):

| Scenario | ZPTE | Twig | Smarty | Blade |
|---|---|---|---|---|
| text-page (compile) | **3.07** | 11.29 | 12.39 | 5.57 |
| text-page (render) | 1.61 | **0.23** | 0.27 | 7.26 |
| data-table (compile) | **0.09** | 0.70 | 0.76 | 0.26 |
| data-table (render) | 0.17 | 0.31 | **0.22** | 0.51 |
| deep-nest (compile) | **0.07** | 0.61 | 1.28 | 0.28 |
| deep-nest (render) | **0.22** | 0.81 | 0.71 | 1.82 |

Interpretation (details in docs/methodology.md):

- **Compile: ZPTE fastest in every scenario** — single-pass streaming
  codegen (no AST construction) is ~1/4 of Twig's cost and faster than
  Blade's, with structural validation fused into the same pass;
- **Render: mixed and scenario-dependent** — deep nesting: ZPTE fastest
  (flat compiled artifact, zero runtime chain); data tables: same league
  as Twig/Smarty; very large static-heavy pages: Twig/Smarty lead
  (heredoc output form costs ~1.6ms on 227KB of static text);
- **Blade renders slowest in most scenarios** — its CompilerEngine
  stats the compiled file on every render.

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
