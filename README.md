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

### Full environment matrix (text-page render, ms)

The two states every include-based engine faces — steady state vs the
2-second post-deploy window:

| Environment | ZPTE heredoc | ZPTE nowdoc | ZPTE quote | ZPTE native | Twig | Smarty | Blade |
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

**PHP version support (tested on OrbStack, cli-on-prot0 / fpm-on-prot0 all pass)**:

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
