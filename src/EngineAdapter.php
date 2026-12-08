<?php

declare(strict_types=1);

namespace PhpTemplateBench;

/**
 * Contract every benchmarked template engine must fulfil.
 *
 * Semantics (production-mode scopes — see docs/methodology.md):
 *
 *   init()    prepare per-process directories / framework objects.
 *   prepare() untimed: write the template source and produce a compiled
 *             artifact once (so render() is a steady-state, cache-hit
 *             execution — the opcache-friendly production shape).
 *   compile() timed: cold-cache compile of the given template source.
 *             The salt MUST be embedded so a new round cannot collide
 *             with stale artifacts. (Compile scope keeps its salt;
 *             render scope must not — see docs/lessons.md lesson 2.)
 *   render()  timed: steady-state render from the compiled artifact
 *             with the given data. MUST return the full output string
 *             (the runner validates its byte length).
 */
interface EngineAdapter
{
    /** Display name used in result tables. */
    public function name(): string;

    /** Installed engine version (empty string if not detectable). */
    public function version(): string;

    /** Whether the engine package is installed in this sandbox. */
    public function available(): bool;

    /** Per-process setup: directories, framework objects. */
    public function init(): void;

    /** Untimed preparation: write source, warm the compiled artifact. */
    public function prepare(string $tpl): void;

    /** Timed cold-cache compile. Salt is appended by the caller. */
    public function compile(string $tpl, string $salt): void;

    /** Timed steady-state render, returns the full output. */
    public function render(array $data): string;

    /**
     * Translate the synthetic ZPTE-syntax template into this engine's
     * syntax (all engines must render the same logical template).
     */
    public function translateSynthetic(string $zpteTemplate): string;

    /**
     * Untimed restore after a cold compile: for engines whose compile
     * scope is in-memory (e.g. pure codegen), re-create the compiled
     * artifact so the next render() is a steady-state cache hit. Most
     * engines persist during compile and implement this as a no-op.
     */
    public function persistArtifact(string $translated): void;

    /**
     * Remove all compiled artifacts (the runner calls this before the
     * timed cold-compile scope).
     */
    public function clearCompiledArtifacts(): void;

    /** Turn default output escaping on/off (scenarios differ). */
    public function setAutoEscape(bool $on): void;

    /**
     * Untimed: backdate the template source mtime (aged variant — the
     * production shape where the source was deployed before the last
     * compile, so freshness checks take the non-tie branch). Engines
     * with in-memory template sources implement this as a no-op
     * (nothing filesystem-backed to age).
     */
    public function ageSource(): void;
}
