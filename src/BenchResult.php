<?php

declare(strict_types=1);

namespace PhpTemplateBench;

/**
 * Result of one engine's benchmark run for one scenario.
 */
final class BenchResult
{
    public function __construct(
        public readonly string $scenario,
        public readonly string $name,
        public readonly string $version,
        public readonly float $compileMs,
        public readonly float $renderMs,
        public readonly float $peakKB,
        public readonly int $outBytes,
        public readonly string $outMd5,
        public readonly float $cpuPerRenderMs = 0.0,
    ) {
    }
}
