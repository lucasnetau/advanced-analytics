<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace EdgeTelemetrics\AdvancedAnalytics\Features;

use RuntimeException;

/**
 * Learns a repeating cycle from a timestamped series and reports how far the
 * current value sits from the level normally seen at this point in the cycle.
 *
 * Stationary level detectors read a refrigerator's compressor cycle as a series
 * of level shifts. Subtracting the phase-conditioned expectation leaves a
 * residual that stays near zero while the process is healthy and grows only
 * when the process itself changes, which is the signal those detectors want.
 *
 * Trough detection runs on a smoothed copy of the series: fridge readings carry
 * minute-scale noise, and picking extrema from the raw points finds hundreds of
 * spurious "cycles" per day.
 *
 * Deliberately conservative. Until enough cycles have been seen the model
 * reports not-ready and callers fall back to raw detection, so a bad model can
 * never suppress findings.
 */
class CycleModel
{
    const int MAX_POINTS = 1440;
    const int SMOOTH_BUCKET_SECONDS = 300;
    const int SCALE_REFRESH_EVERY = 16;

    protected int $phaseBins = 24;
    protected float $minHistorySeconds = 7200.0;
    protected float $minPeriodSeconds = 1800.0;
    protected float $maxPeriodSeconds = 43200.0;
    protected float $maxGapSeconds = 3600.0;
    protected int $minSamplesPerBin = 2;
    protected int $minCycles = 2;

    /** @var array<int, float> epoch seconds, oldest first */
    protected array $times = [];

    /** @var array<int, float> values, aligned with $times */
    protected array $values = [];

    /** @var array<int, float> residuals observed against the current model */
    protected array $residuals = [];

    /** @var array<int, float|null> expected level per phase bin */
    protected array $profile = [];

    protected ?float $scale = null;
    protected int $sinceScaleRefresh = 0;
    protected ?float $period = null;
    protected ?float $anchor = null;
    protected int $cycles = 0;
    protected int $version = 1;

    public function __construct(
        int $phaseBins = 24,
        float $minHistorySeconds = 7200.0,
        float $minPeriodSeconds = 3600.0,
        float $maxPeriodSeconds = 43200.0,
    ) {
        $this->phaseBins = max(4, $phaseBins);
        $this->minHistorySeconds = $minHistorySeconds;
        $this->minPeriodSeconds = $minPeriodSeconds;
        $this->maxPeriodSeconds = $maxPeriodSeconds;
    }

    public function observe(float $timestamp, float $value): void
    {
        if (!is_finite($timestamp) || !is_finite($value)) {
            return;
        }

        $last = $this->times !== [] ? $this->times[count($this->times) - 1] : null;
        if ($last !== null) {
            if ($timestamp < $last) {
                throw new RuntimeException('CycleModel requires strictly increasing timestamps');
            }
            if ($timestamp === $last) {
                return;
            }
            if ($timestamp - $last > $this->maxGapSeconds) {
                $this->invalidate();
            }
        }

        $this->times[] = $timestamp;
        $this->values[] = $value;
        $this->decimate();
        $this->refit();

        if ($this->isReady()) {
            $expected = $this->expected($timestamp);
            if ($expected !== null) {
                $this->residuals[] = $value - $expected;
            }
        }
    }

    public function isReady(): bool
    {
        return $this->period !== null && $this->cycles >= $this->minCycles;
    }

    public function periodSeconds(): ?float
    {
        return $this->period;
    }

    public function cycleCount(): int
    {
        return $this->cycles;
    }

    public function confidence(): float
    {
        return $this->isReady() ? min(1.0, $this->cycles / 4) : 0.0;
    }

    public function version(): int
    {
        return $this->version;
    }

    /**
     * Position within the cycle, 0.0 at the anchor trough through 1.0.
     */
    public function phase(float $timestamp): ?float
    {
        if (!$this->isReady()) {
            return null;
        }
        return $this->phaseFor($timestamp);
    }

    /**
     * Level normally observed at this phase, averaged over observed cycles.
     */
    public function expected(float $timestamp): ?float
    {
        if (!$this->isReady()) {
            return null;
        }
        $phase = $this->phaseFor($timestamp);
        return $this->profile[$this->binFor($phase)] ?? null;
    }

    public function residual(float $timestamp, float $value): ?float
    {
        $expected = $this->expected($timestamp);
        return $expected === null ? null : $value - $expected;
    }

    /**
     * Robust spread of the residuals seen so far, for judging how unusual one
     * is. Refreshed periodically rather than per sample; the underlying data
     * changes slowly.
     */
    public function residualScale(float $timestamp): ?float
    {
        if (!$this->isReady()) {
            return null;
        }

        if ($this->scale === null || ++$this->sinceScaleRefresh >= self::SCALE_REFRESH_EVERY) {
            $this->scale = $this->computeScale();
            $this->sinceScaleRefresh = 0;
        }

        return $this->scale;
    }

    public function invalidate(): void
    {
        $this->times = [];
        $this->values = [];
        $this->residuals = [];
        $this->profile = [];
        $this->scale = null;
        $this->sinceScaleRefresh = 0;
        $this->period = null;
        $this->anchor = null;
        $this->cycles = 0;
        $this->version++;
    }

    /**
     * @return array<string, mixed>
     */
    public function getState(): array
    {
        return [
            'schema' => 1,
            'phaseBins' => $this->phaseBins,
            'times' => $this->times,
            'values' => $this->values,
            'residuals' => $this->residuals,
            'period' => $this->period,
            'anchor' => $this->anchor,
            'cycles' => $this->cycles,
            'version' => $this->version,
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function restoreState(array $state): void
    {
        $this->phaseBins = (int)($state['phaseBins'] ?? $this->phaseBins);
        $this->times = array_map('floatval', $state['times'] ?? []);
        $this->values = array_map('floatval', $state['values'] ?? []);
        $this->residuals = array_map('floatval', $state['residuals'] ?? []);
        $this->period = isset($state['period']) ? (float)$state['period'] : null;
        $this->anchor = isset($state['anchor']) ? (float)$state['anchor'] : null;
        $this->cycles = (int)($state['cycles'] ?? 0);
        $this->version = (int)($state['version'] ?? 1);
        $this->refit();
    }

    private function decimate(): void
    {
        while (count($this->times) > self::MAX_POINTS) {
            $keptTimes = [];
            $keptValues = [];
            $n = count($this->times);
            for ($i = 0; $i < $n; $i++) {
                if ($i % 2 === 0 || $i === $n - 1) {
                    $keptTimes[] = $this->times[$i];
                    $keptValues[] = $this->values[$i];
                }
            }
            $this->times = $keptTimes;
            $this->values = $keptValues;
        }
    }

    /**
     * Period from trough-to-trough intervals on the smoothed series, so a
     * compressor cycle that spends most of its time rising is not mistaken for
     * a faster one, and sensor noise is not mistaken for a cycle at all.
     */
    private function refit(): void
    {
        $this->period = null;
        $this->anchor = null;
        $this->cycles = 0;
        $this->profile = [];

        $smooth = $this->smoothedSeries();
        if (count($smooth) < 4) {
            return;
        }

        $troughs = self::findTroughs($smooth);
        if (count($troughs) < 2) {
            return;
        }

        $intervals = [];
        for ($i = 1; $i < count($troughs); $i++) {
            $intervals[] = $troughs[$i][0] - $troughs[$i - 1][0];
        }
        sort($intervals);
        $period = self::medianOf($intervals);
        if ($period < $this->minPeriodSeconds || $period > $this->maxPeriodSeconds) {
            return;
        }

        $span = $this->times[count($this->times) - 1] - $this->times[0];
        if ($span < $this->minHistorySeconds) {
            return;
        }

        $this->period = $period;
        $this->anchor = $troughs[0][0];
        $this->cycles = (int)floor($span / $period);
        $this->profile = $this->buildProfile();
    }

    /**
     * Bucket means, so extrema are found on the process shape rather than on
     * individual readings.
     *
     * @return array<int, array{0: float, 1: float}>
     */
    private function smoothedSeries(): array
    {
        $out = [];
        $bucketStart = null;
        $sum = 0.0;
        $count = 0;

        foreach ($this->times as $index => $timestamp) {
            if ($bucketStart === null) {
                $bucketStart = $timestamp;
            }
            $sum += $this->values[$index];
            $count++;

            if ($timestamp - $bucketStart >= self::SMOOTH_BUCKET_SECONDS) {
                $out[] = [$bucketStart + self::SMOOTH_BUCKET_SECONDS / 2, $sum / $count];
                $bucketStart = $timestamp;
                $sum = 0.0;
                $count = 0;
            }
        }

        if ($count > 0 && $bucketStart !== null) {
            $out[] = [$bucketStart + self::SMOOTH_BUCKET_SECONDS / 2, $sum / $count];
        }

        return $out;
    }

    /**
     * Troughs at least half a minimum period apart, keeping the deeper of any
     * close pair. Without this floor, sensor wiggle registers as a fast cycle
     * and the estimated period collapses towards the sampling interval.
     *
     * @param array<int, array{0: float, 1: float}> $series
     * @return array<int, array{0: float, 1: float}>
     */
    private function findTroughs(array $series): array
    {
        $candidates = [];
        $n = count($series);
        for ($i = 1; $i < $n - 1; $i++) {
            if ($series[$i][1] < $series[$i - 1][1] && $series[$i][1] <= $series[$i + 1][1]) {
                $candidates[] = $series[$i];
            }
        }

        $spacing = $this->minPeriodSeconds / 2;
        $troughs = [];
        foreach ($candidates as $candidate) {
            $last = end($troughs);
            if ($last !== false && $candidate[0] - $last[0] < $spacing) {
                if ($candidate[1] < $last[1]) {
                    $troughs[count($troughs) - 1] = $candidate;
                }
                continue;
            }
            $troughs[] = $candidate;
        }

        return $troughs;
    }

    /**
     * @return array<int, float|null>
     */
    private function buildProfile(): array
    {
        $sums = array_fill(0, $this->phaseBins, 0.0);
        $counts = array_fill(0, $this->phaseBins, 0);

        foreach ($this->times as $index => $timestamp) {
            $bin = $this->binFor($this->phaseFor($timestamp));
            $sums[$bin] += $this->values[$index];
            $counts[$bin]++;
        }

        $total = array_sum($sums);
        $totalCount = array_sum($counts);
        $fallback = $totalCount > 0 ? $total / $totalCount : null;

        $profile = [];
        for ($bin = 0; $bin < $this->phaseBins; $bin++) {
            $profile[$bin] = $counts[$bin] >= $this->minSamplesPerBin
                ? $sums[$bin] / $counts[$bin]
                : $fallback;
        }
        return $profile;
    }

    private function computeScale(): ?float
    {
        if (count($this->residuals) < 5) {
            return null;
        }
        $sorted = $this->residuals;
        sort($sorted);
        $median = self::medianOf($sorted);
        $deviations = array_map(fn(float $r) => abs($r - $median), $sorted);
        sort($deviations);
        return max(self::medianOf($deviations), 0.01);
    }

    private function phaseFor(float $timestamp): float
    {
        $elapsed = $timestamp - (float)$this->anchor;
        $phase = fmod(fmod($elapsed, (float)$this->period) + (float)$this->period, (float)$this->period);
        return $phase / (float)$this->period;
    }

    private function binFor(float $phase): int
    {
        return min($this->phaseBins - 1, (int)floor($phase * $this->phaseBins));
    }

    /**
     * @param float[] $sorted
     */
    private static function medianOf(array $sorted): float
    {
        $n = count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        return $n % 2 === 1
            ? $sorted[intdiv($n, 2)]
            : ($sorted[intdiv($n, 2) - 1] + $sorted[intdiv($n, 2)]) / 2;
    }
}
