<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics;

use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use JsonSerializable;
use function array_slice;
use function array_sum;
use function count;
use function max;
use function round;
use function sqrt;

/**
 * Feature engineering calculator — computes derived features from raw sensor measurements.
 *
 * Stateful: maintains rolling buffers for SMA, statistics, and baseline.
 * Stateless helpers (calculateStdDev, calculateRegression, sigfig) are static.
 *
 * No EventCorrelation dependency. Designed to be used by Rule wrappers.
 */
class FeatureCalculator implements JsonSerializable
{
    const int SMA3_WINDOW = 3;
    const int SMA5_WINDOW = 5;
    const int STATS_WINDOW = 20;
    const int BASELINE_WINDOW = 1000;
    const float EMA_ALPHA = 0.3;
    const float DEADBAND = 0.001;
    const int MAX_SIG_FIG = 6;

    /** @var float[] Rolling buffer of raw values (max SMA5_WINDOW) */
    protected array $values = [];

    /** @var float[] Rolling buffer for short-term mean/stddev (max STATS_WINDOW) */
    protected array $statsBuffer = [];

    /** @var float[] Rolling buffer for baseline mean/stddev (max BASELINE_WINDOW) */
    protected array $baselineBuffer = [];

    protected ?float $ema = null;
    protected ?float $prevValue = null;
    protected int $sigFigs = 0;

    /**
     * Feed a raw value and compute all features.
     *
     * @return array<string, mixed> flat feature array keyed by Feature->value
     */
    public function compute(float $raw): array
    {
        // ponytail: sigFigs is a monotonic max — once a high-precision sample arrives, output
        // rounding never drops below that precision. This is intentional: relaxing precision
        // causes small statistical values (stddev, noise) to round to 0.0 and break detector
        // ratios. The cosmetic cost is extra trailing zeros after a transient high-precision
        // sample; the correctness benefit is no precision loss. Capped at MAX_SIG_FIG.
        $this->sigFigs = max($this->sigFigs, self::sigfig($raw));
        $raw = round($raw, $this->sigFigs);

        // Maintain rolling buffers
        $this->values[] = $raw;
        if (count($this->values) > self::SMA5_WINDOW) {
            $this->values = array_slice($this->values, -self::SMA5_WINDOW);
        }

        $this->statsBuffer[] = $raw;
        if (count($this->statsBuffer) > self::STATS_WINDOW) {
            $this->statsBuffer = array_slice($this->statsBuffer, -self::STATS_WINDOW);
        }

        $this->baselineBuffer[] = $raw;
        if (count($this->baselineBuffer) > self::BASELINE_WINDOW) {
            $this->baselineBuffer = array_slice($this->baselineBuffer, -self::BASELINE_WINDOW);
        }

        // SMA3
        $sma3Window = array_slice($this->values, -self::SMA3_WINDOW);
        $sma3 = count($sma3Window) >= self::SMA3_WINDOW
            ? round(array_sum($sma3Window) / count($sma3Window), $this->sigFigs)
            : null;

        // SMA5
        $sma5 = count($this->values) >= self::SMA5_WINDOW
            ? round(array_sum($this->values) / count($this->values), $this->sigFigs)
            : null;

        // EMA
        $this->ema = $this->ema === null
            ? $raw
            : round(self::EMA_ALPHA * $raw + (1 - self::EMA_ALPHA) * $this->ema, $this->sigFigs);

        // Derivative
        $derivative = $this->prevValue !== null
            ? round($raw - $this->prevValue, $this->sigFigs)
            : null;

        // Noise (rolling std dev over SMA5 window)
        $noise = self::calculateStdDev($this->values, $this->sigFigs);

        // Short-term mean/stddev (20 samples)
        $mean = count($this->statsBuffer) >= 2
            ? round(array_sum($this->statsBuffer) / count($this->statsBuffer), $this->sigFigs)
            : null;
        $stddev = self::calculateStdDev($this->statsBuffer, $this->sigFigs);

        // Baseline mean/stddev
        // ponytail: named "24h" but is a 1000-sample rolling window, not time-bounded.
        // Under non-periodic sampling the label is approximate. Upgrade path: accept
        // timestamps in compute() and use a true time-bounded window.
        $mean24h = count($this->baselineBuffer) >= 2
            ? round(array_sum($this->baselineBuffer) / count($this->baselineBuffer), $this->sigFigs)
            : null;
        $stddev24h = self::calculateStdDev($this->baselineBuffer, $this->sigFigs);

        // Deadband-adjusted direction
        $direction = 0;
        if ($derivative !== null) {
            $threshold = max(abs($raw) * self::DEADBAND, self::DEADBAND);
            if ($derivative > $threshold) {
                $direction = 1;
            } elseif ($derivative < -$threshold) {
                $direction = -1;
            }
        }

        $this->prevValue = $raw;

        // SPC control limits (center ± 3σ)
        $controlLimitCenter = $mean24h;
        $controlLimitUpper = ($mean24h !== null && $stddev24h !== null) ? $mean24h + 3 * $stddev24h : null;
        $controlLimitLower = ($mean24h !== null && $stddev24h !== null) ? $mean24h - 3 * $stddev24h : null;

        // Linear regression over stats buffer
        $regression = self::calculateRegression($this->statsBuffer, $this->sigFigs);

        return [
            Feature::RAW->value => $raw,
            Feature::SMA3->value => $sma3,
            Feature::SMA5->value => $sma5,
            Feature::EMA->value => $this->ema,
            Feature::DERIVATIVE->value => $derivative,
            Feature::NOISE->value => $noise,
            Feature::DIRECTION->value => $direction,
            Feature::MEAN->value => $mean,
            Feature::STDDEV->value => $stddev,
            Feature::MEAN_24H->value => $mean24h,
            Feature::STDDEV_24H->value => $stddev24h,
            Feature::CONTROL_LIMIT_UPPER->value => $controlLimitUpper,
            Feature::CONTROL_LIMIT_LOWER->value => $controlLimitLower,
            Feature::CONTROL_LIMIT_CENTER->value => $controlLimitCenter,
            Feature::REGRESSION_SLOPE->value => $regression['slope'],
            Feature::REGRESSION_R2->value => $regression['r2'],
        ];
    }

    public function getSigFigs(): int
    {
        return $this->sigFigs;
    }

    public function reset(): void
    {
        $this->values = [];
        $this->statsBuffer = [];
        $this->baselineBuffer = [];
        $this->ema = null;
        $this->prevValue = null;
        $this->sigFigs = 0;
    }

    /**
     * @param float[] $values
     */
    public static function calculateStdDev(array $values, int $sigFigs = 0): ?float
    {
        $n = count($values);
        if ($n < 2) {
            return null;
        }

        $mean = array_sum($values) / $n;
        $sumSqDiff = 0.0;
        foreach ($values as $v) {
            $diff = $v - $mean;
            $sumSqDiff += $diff * $diff;
        }

        return round(sqrt($sumSqDiff / ($n - 1)), $sigFigs);
    }

    /**
     * Simple linear regression over a values array.
     * x = index (0, 1, ..., n-1), y = values.
     *
     * @param float[] $values
     * @return array{slope: ?float, intercept: ?float, r2: ?float}
     */
    public static function calculateRegression(array $values, int $sigFigs = 0): array
    {
        $n = count($values);
        if ($n < 3) {
            return ['slope' => null, 'intercept' => null, 'r2' => null];
        }

        $sumX = 0.0;
        $sumY = 0.0;
        $sumXY = 0.0;
        $sumX2 = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $x = (float)$i;
            $y = $values[$i];
            $sumX += $x;
            $sumY += $y;
            $sumXY += $x * $y;
            $sumX2 += $x * $x;
        }

        $denom = $n * $sumX2 - $sumX * $sumX;
        if ($denom == 0.0) {
            return ['slope' => null, 'intercept' => null, 'r2' => null];
        }

        $slope = ($n * $sumXY - $sumX * $sumY) / $denom;
        $intercept = ($sumY - $slope * $sumX) / $n;

        // R² = 1 - SS_res / SS_tot
        $meanY = $sumY / $n;
        $ssTot = 0.0;
        $ssRes = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $predicted = $intercept + $slope * $i;
            $diff = $values[$i] - $meanY;
            $ssTot += $diff * $diff;
            $resid = $values[$i] - $predicted;
            $ssRes += $resid * $resid;
        }

        $r2 = $ssTot > 0.0 ? 1.0 - ($ssRes / $ssTot) : 1.0;

        return [
            'slope' => round($slope, $sigFigs),
            'intercept' => round($intercept, $sigFigs),
            'r2' => round($r2, 4),
        ];
    }

    /**
     * Calculate the significant figures after the decimal for a given value.
     */
    public static function sigfig(float|int $number): int
    {
        $number = (string)$number;
        $vals = explode('.', $number);
        if (!isset($vals[1])) {
            return 0;
        }
        $sig = 0;
        $decimals = str_split($vals[1]);
        for ($i = 0; $i < count($decimals); $i++) {
            if ($decimals[$i] > 0) {
                $sig = $i + 1;
            }
        }
        return min($sig, self::MAX_SIG_FIG);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'values' => $this->values,
            'statsBuffer' => $this->statsBuffer,
            'baselineBuffer' => $this->baselineBuffer,
            'ema' => $this->ema,
            'prevValue' => $this->prevValue,
            'sigfig' => $this->sigFigs,
        ];
    }

    /** @param array<string, mixed> $metrics */
    public function restoreState(array $metrics): void
    {
        $this->values = $metrics['values'] ?? [];
        $this->statsBuffer = $metrics['statsBuffer'] ?? [];
        $this->baselineBuffer = $metrics['baselineBuffer'] ?? [];
        $this->ema = $metrics['ema'] ?? null;
        $this->prevValue = $metrics['prevValue'] ?? null;
        $this->sigFigs = $metrics['sigfig'] ?? 0;
    }
}
