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

    const string MODE_SAMPLE = 'sample';
    const string MODE_TIME = 'time';

    /** Robust-scale window (bounded so median/MAD stay O(n) per sample). */
    const int ROBUST_WINDOW = 200;

    /** True 24h baseline window used in time mode. */
    const float BASELINE_24H_SECONDS = 86400.0;

    /** Interval the fixed EMA_ALPHA is calibrated for, used for time decay. */
    const float EMA_REFERENCE_SECONDS = 60.0;

    /** @var float[] Rolling buffer of raw values (max SMA5_WINDOW) */
    protected array $values = [];

    /** @var float[] Rolling buffer for short-term mean/stddev (max STATS_WINDOW) */
    protected array $statsBuffer = [];

    /** @var float[] Rolling buffer for baseline mean/stddev */
    protected array $baselineBuffer = [];

    /** @var array<int, float|null> Epoch seconds parallel to $values (null in sample mode) */
    protected array $valueTimes = [];

    /** @var array<int, float|null> Epoch seconds parallel to $statsBuffer */
    protected array $statsTimes = [];

    /** @var array<int, float|null> Epoch seconds parallel to $baselineBuffer */
    protected array $baselineTimes = [];

    protected ?float $ema = null;
    protected ?float $prevValue = null;
    protected ?float $prevTime = null;
    protected int $sigFigs = 0;

    protected string $mode = self::MODE_SAMPLE;
    protected bool $used = false;
    protected bool $warmingUp = true;
    protected bool $gapReset = false;
    protected int $sampleCount = 0;
    protected float $maxGapSeconds = 900.0;
    protected int $warmupSamples = 5;
    protected float $warmupSeconds = 300.0;
    protected ?int $lastSequence = null;
    protected ?float $lastTimestamp = null;
    protected ?float $firstTimestamp = null;

    /**
     * Feed a raw value and compute all features.
     *
     * Legacy sample-mode adapter: every row counts as one sample, so rates are
     * per-sample and windows are sample-bounded. Use computeMeasurement() when
     * timestamps are available.
     *
     * Non-finite input (NaN, INF) is rejected: no buffer, EMA or baseline state
     * is updated and every feature comes back unavailable, so downstream
     * detectors see a missing value rather than a poisoned one.
     *
     * @return array<string, mixed> flat feature array keyed by Feature->value
     */
    public function compute(float $raw): array
    {
        $this->assertMode(self::MODE_SAMPLE);
        return $this->engine($raw, null, Measurement::QUALITY_COMPUTED);
    }
    /**
     * Canonical timestamped entry point.
     *
     * Windows are bounded by elapsed time, rates are per second, and a gap
     * larger than the configured maximum resets short-term state instead of
     * being scored as a normal step.
     *
     * @return array<string, mixed> flat feature array keyed by Feature->value
     */
    public function computeMeasurement(Measurement $measurement): array
    {
        $this->assertMode(self::MODE_TIME);

        $timestamp = $measurement->epochSeconds();
        $this->assertOrdering($measurement, $timestamp);

        $features = $this->engine($measurement->value, $timestamp, $measurement->quality, $measurement->sequence);
        $features['sensor_id'] = $measurement->sensorId;
        $features['datetime'] = $measurement->observedAt->format('Y-m-d\TH:i:sP');
        $features['quality'] = $measurement->quality;
        return $features;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function isWarmingUp(): bool
    {
        return $this->warmingUp;
    }

    public function isBaselineReady(): bool
    {
        return !$this->warmingUp;
    }

    public function setMaxGapSeconds(float $seconds): self
    {
        $this->maxGapSeconds = $seconds;
        return $this;
    }

    public function setWarmup(int $minSamples, float $minSeconds): self
    {
        $this->warmupSamples = $minSamples;
        $this->warmupSeconds = $minSeconds;
        return $this;
    }

    /**
     * Identifies the windowing/time basis of this state; restoring a mismatched
     * fingerprint would silently mix time bases.
     */
    public function configFingerprint(): string
    {
        return substr(hash('sha256', json_encode([
            'mode' => $this->mode,
            'stats' => self::STATS_WINDOW,
            'baseline' => $this->mode === self::MODE_TIME ? self::BASELINE_24H_SECONDS : self::BASELINE_WINDOW,
            'ema' => self::EMA_ALPHA,
            'emaRef' => self::EMA_REFERENCE_SECONDS,
            'maxGap' => $this->maxGapSeconds,
            'warmupSamples' => $this->warmupSamples,
            'warmupSeconds' => $this->warmupSeconds,
        ], JSON_THROW_ON_ERROR)), 0, 16);
    }

    private function assertMode(string $mode): void
    {
        if ($this->used && $this->mode !== $mode) {
            throw new \RuntimeException(
                "FeatureCalculator is in {$this->mode} mode; cannot feed a {$mode}-mode measurement. "
                . 'Use a separate calculator per time base, or reset() between modes.',
            );
        }
        $this->mode = $mode;
        $this->used = true;
    }

    /**
     * Reject duplicate or out-of-order observations in time mode. Repeated
     * timestamps with a higher sequence are accepted (same-instant corrections).
     */
    private function assertOrdering(Measurement $measurement, float $timestamp): void
    {
        if ($this->lastTimestamp === null) {
            return;
        }

        if ($timestamp < $this->lastTimestamp) {
            throw new \InvalidArgumentException(
                'Out-of-order measurement: ' . $measurement->observedAt->format('Y-m-d\TH:i:sP')
                . ' precedes ' . gmdate('Y-m-d\TH:i:sP', (int)$this->lastTimestamp),
            );
        }

        if ($timestamp === $this->lastTimestamp
            && $measurement->sequence !== null
            && $this->lastSequence !== null
            && $measurement->sequence <= $this->lastSequence) {
            throw new \InvalidArgumentException(
                "Duplicate or out-of-order sequence {$measurement->sequence} at "
                . $measurement->observedAt->format('Y-m-d\TH:i:sP'),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function engine(float $raw, ?float $timestamp, string $quality, ?int $sequence = null): array
    {
        if (!is_finite($raw)) {
            return self::unavailableFeatures();
        }

        $timeMode = $timestamp !== null;
        $interval = null;
        $gapReset = false;

        if ($timeMode) {
            $interval = $this->prevTime === null ? null : $timestamp - $this->prevTime;

            if ($interval !== null && $interval > $this->maxGapSeconds) {
                $this->resetShortTerm();
                $gapReset = true;
                $interval = null;
            }
            $this->firstTimestamp ??= $timestamp;
        }

        $this->warmingUp = $this->isWarmingUpFor($timestamp);
        $this->gapReset = $gapReset;

        // A non-computed value is scored but never learned from.
        $learn = $quality === Measurement::QUALITY_COMPUTED;

        // ponytail: sigFigs is a monotonic max — once a high-precision sample arrives, output
        // rounding never drops below that precision. This is intentional: relaxing precision
        // causes small statistical values (stddev, noise) to round to 0.0 and break detector
        // ratios. The cosmetic cost is extra trailing zeros after a transient high-precision
        // sample; the correctness benefit is no precision loss. Capped at MAX_SIG_FIG.
        $this->sigFigs = max($this->sigFigs, self::sigfig($raw));
        $raw = round($raw, $this->sigFigs);

        $derivativePerSecond = $this->prevValue !== null && $interval !== null && $interval > 0.0
            ? ($raw - $this->prevValue) / $interval
            : null;

        // Causal boundary: every feature used to SCORE this observation is
        // computed from the buffers as they stand strictly before it. The
        // current sample is appended afterwards, so a single large spike can
        // never inflate the mean, scale, regression or control limits that judge
        // it. Level/smoothing features (SMA, EMA, derivative, noise) are state
        // features and do include the current value by design.
        $priorStats = $this->statsBuffer;
        $priorStatsTimes = $this->statsTimes;
        $priorBaseline = $this->baselineBuffer;
        $priorBaselineTimes = $this->baselineTimes;

        $priorMean = count($priorStats) >= 2
            ? round(array_sum($priorStats) / count($priorStats), $this->sigFigs)
            : null;
        $priorStdDev = self::calculateStdDev($priorStats, $this->sigFigs);
        $priorMean24h = count($priorBaseline) >= 2
            ? round(array_sum($priorBaseline) / count($priorBaseline), $this->sigFigs)
            : null;
        $priorStdDev24h = self::calculateStdDev($priorBaseline, $this->sigFigs);
        $priorRegression = $timeMode
            ? self::calculateRegressionOverTime($priorStats, $priorStatsTimes, $this->sigFigs)
            : self::calculateRegression($priorStats, $this->sigFigs);
        $priorRobust = $timeMode
            ? self::robustScale($priorBaseline, $this->sigFigs)
            : ['median' => null, 'mad' => null];

        // Maintain rolling buffers
        $this->values[] = $raw;
        $this->valueTimes[] = $timestamp;
        if (count($this->values) > self::SMA5_WINDOW) {
            $this->values = array_slice($this->values, -self::SMA5_WINDOW);
            $this->valueTimes = array_slice($this->valueTimes, -self::SMA5_WINDOW);
        }

        $this->statsBuffer[] = $raw;
        $this->statsTimes[] = $timestamp;
        if (count($this->statsBuffer) > self::STATS_WINDOW) {
            $this->statsBuffer = array_slice($this->statsBuffer, -self::STATS_WINDOW);
            $this->statsTimes = array_slice($this->statsTimes, -self::STATS_WINDOW);
        }

        $this->baselineBuffer[] = $raw;
        $this->baselineTimes[] = $timestamp;
        if ($timeMode) {
            $this->evictBaseline($timestamp);
        } elseif (count($this->baselineBuffer) > self::BASELINE_WINDOW) {
            $this->baselineBuffer = array_slice($this->baselineBuffer, -self::BASELINE_WINDOW);
            $this->baselineTimes = array_slice($this->baselineTimes, -self::BASELINE_WINDOW);
        }

        if ($learn) {
            $this->sampleCount++;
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

        // EMA — time-adjusted so the smoothing constant reflects elapsed time
        if ($timeMode) {
            $this->ema = $this->ema === null
                ? $raw
                : round($this->ema + $this->decayedAlpha($interval) * ($raw - $this->ema), $this->sigFigs);
        } else {
            $this->ema = $this->ema === null
                ? $raw
                : round(self::EMA_ALPHA * $raw + (1 - self::EMA_ALPHA) * $this->ema, $this->sigFigs);
        }

        // Derivative: per second with timestamps, per sample in legacy mode
        $derivative = $this->prevValue !== null
            ? ($timeMode
                ? ($derivativePerSecond !== null ? round($derivativePerSecond, $this->sigFigs) : null)
                : round($raw - $this->prevValue, $this->sigFigs))
            : null;

        // Noise (rolling std dev over SMA5 window)
        $noise = self::calculateStdDev($this->values, $this->sigFigs);

        // Scoring statistics all come from the pre-observation buffers above.
        $mean = $priorMean;
        $stddev = $priorStdDev;

        // Baseline mean/stddev. Time mode bounds the window by duration so the
        // "24h" name is true; sample mode keeps the historical 1000-sample window.
        $mean24h = $priorMean24h;
        $stddev24h = $priorStdDev24h;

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
        if ($timeMode) {
            $this->prevTime = $timestamp;
        }

        // SPC control limits (center ± 3σ)
        $controlLimitCenter = $mean24h;
        $controlLimitUpper = ($mean24h !== null && $stddev24h !== null) ? $mean24h + 3 * $stddev24h : null;
        $controlLimitLower = ($mean24h !== null && $stddev24h !== null) ? $mean24h - 3 * $stddev24h : null;

        // Linear regression over the pre-observation stats buffer
        $regression = $priorRegression;

        $robust = $priorRobust;
        $forecast = ($mean !== null && $regression['slope'] !== null)
            ? $mean + $regression['slope']
            : null;

        $slopeFeature = $timeMode
            ? ($regression['slopePerSecond'] ?? null)
            : $regression['slope'];

        $features = [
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
            Feature::REGRESSION_SLOPE->value => $slopeFeature,
            Feature::REGRESSION_R2->value => $regression['r2'],
            Feature::SAMPLE_INTERVAL->value => $interval !== null ? round($interval, 3) : null,
            Feature::SAMPLE_AGE->value => $interval !== null ? round($interval, 3) : null,
            Feature::FORECAST_RESIDUAL->value => $forecast !== null ? round($raw - $forecast, $this->sigFigs) : null,
            Feature::MEDIAN->value => $robust['median'],
            Feature::MAD->value => $robust['mad'],
            Feature::RANGE_5M->value => $this->rangeOver(300.0, $timestamp),
            Feature::RANGE_1H->value => $this->rangeOver(3600.0, $timestamp),
            Feature::WARMUP->value => $this->warmingUp ? 1 : 0,
            Feature::GAP_RESET->value => $gapReset ? 1 : 0,
        ];

        if ($timeMode) {
            $this->lastTimestamp = $timestamp;
            $this->lastSequence = $sequence;
        }

        return $features;
    }

    /**
     * A gap means the short-term picture is unknown: drop it rather than let the
     * next sample score against stale context. The long baseline survives so the
     * detector does not have to relearn the process from scratch.
     */
    private function resetShortTerm(): void
    {
        $this->values = [];
        $this->valueTimes = [];
        $this->statsBuffer = [];
        $this->statsTimes = [];
        $this->ema = null;
        $this->prevValue = null;
    }

    private function isWarmingUpFor(?float $timestamp): bool
    {
        if ($this->sampleCount < $this->warmupSamples) {
            return true;
        }
        if ($timestamp !== null && $this->firstTimestamp !== null) {
            return ($timestamp - $this->firstTimestamp) < $this->warmupSeconds;
        }
        return false;
    }

    private function decayedAlpha(?float $interval): float
    {
        if ($interval === null || $interval <= 0.0) {
            return self::EMA_ALPHA;
        }
        $ratio = $interval / self::EMA_REFERENCE_SECONDS;
        if ($ratio <= 0.0) {
            return self::EMA_ALPHA;
        }
        if ($ratio >= 1.0) {
            return min(1.0, self::EMA_ALPHA * $ratio);
        }
        return 1.0 - (1.0 - self::EMA_ALPHA) ** $ratio;
    }

    private function evictBaseline(float $timestamp): void
    {
        $cutoff = $timestamp - self::BASELINE_24H_SECONDS;
        $keep = [];
        $keepTimes = [];
        foreach ($this->baselineBuffer as $index => $value) {
            $time = $this->baselineTimes[$index] ?? null;
            if ($time === null || $time >= $cutoff) {
                $keep[] = $value;
                $keepTimes[] = $time;
            }
        }
        $this->baselineBuffer = $keep;
        $this->baselineTimes = $keepTimes;
    }

    private function rangeOver(float $seconds, ?float $timestamp): ?float
    {
        if ($timestamp === null || count($this->statsBuffer) < 2) {
            return null;
        }
        $cutoff = $timestamp - $seconds;
        $values = [];
        foreach ($this->statsBuffer as $index => $value) {
            $time = $this->statsTimes[$index] ?? null;
            if ($time !== null && $time >= $cutoff) {
                $values[] = $value;
            }
        }
        return count($values) < 2 ? null : round(max($values) - min($values), $this->sigFigs);
    }

    /**
     * @param float[] $values
     * @return array{median: ?float, mad: ?float}
     */
    private static function robustScale(array $values, int $sigFigs): array
    {
        if (count($values) < 5) {
            return ['median' => null, 'mad' => null];
        }
        $window = array_slice($values, -self::ROBUST_WINDOW);
        sort($window);
        $count = count($window);
        $median = $count % 2 === 1
            ? $window[intdiv($count, 2)]
            : ($window[intdiv($count, 2) - 1] + $window[intdiv($count, 2)]) / 2;

        $deviations = array_map(fn(float $v) => abs($v - $median), $window);
        sort($deviations);
        $mad = $deviations[$count % 2 === 1 ? intdiv($count, 2) : intdiv($count, 2) - 1];

        return ['median' => round($median, $sigFigs), 'mad' => round($mad, $sigFigs)];
    }

    /**
     * Regression against epoch-relative seconds, so slope is change per second.
     *
     * @param float[] $values
     * @param array<int, float|null> $times
     * @return array{slope: ?float, slopePerSecond: ?float, intercept: ?float, r2: ?float}
     */
    public static function calculateRegressionOverTime(array $values, array $times, int $sigFigs = 0): array
    {
        $n = count($values);
        if ($n < 3) {
            return ['slope' => null, 'slopePerSecond' => null, 'intercept' => null, 'r2' => null];
        }

        $origin = null;
        foreach ($times as $time) {
            if ($time !== null) {
                $origin = $time;
                break;
            }
        }
        if ($origin === null) {
            $fallback = self::calculateRegression($values, $sigFigs);
            return [
                'slope' => $fallback['slope'],
                'slopePerSecond' => null,
                'intercept' => $fallback['intercept'],
                'r2' => $fallback['r2'],
            ];
        }

        $xs = [];
        foreach ($times as $time) {
            $xs[] = (float)($time - $origin);
        }

        $result = self::calculateRegressionPair($xs, $values, $sigFigs);
        $slope = $result['slope'];
        $result['slopePerSecond'] = $slope === null ? null : round($slope, $sigFigs + 6);

        return $result;
    }

    public function getSigFigs(): int
    {
        return $this->sigFigs;
    }

    /**
     * @return array<string, null>
     */
    private static function unavailableFeatures(): array
    {
        $features = [];
        foreach (Feature::cases() as $feature) {
            $features[$feature->value] = null;
        }
        return $features;
    }

    public function reset(): void
    {
        $this->values = [];
        $this->valueTimes = [];
        $this->statsBuffer = [];
        $this->statsTimes = [];
        $this->baselineBuffer = [];
        $this->baselineTimes = [];
        $this->ema = null;
        $this->prevValue = null;
        $this->prevTime = null;
        $this->sigFigs = 0;
        $this->used = false;
        $this->warmingUp = true;
        $this->gapReset = false;
        $this->sampleCount = 0;
        $this->lastSequence = null;
        $this->lastTimestamp = null;
        $this->firstTimestamp = null;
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

        $xs = [];
        for ($i = 0; $i < $n; $i++) {
            $xs[] = (float)$i;
        }

        return self::calculateRegressionPair($xs, $values, $sigFigs);
    }

    /**
     * Ordinary least squares for an explicit x/y pair.
     *
     * @param float[] $xs
     * @param float[] $ys
     * @return array{slope: ?float, intercept: ?float, r2: ?float}
     */
    public static function calculateRegressionPair(array $xs, array $ys, int $sigFigs = 0): array
    {
        $n = count($ys);
        if ($n < 3 || count($xs) !== $n) {
            return ['slope' => null, 'intercept' => null, 'r2' => null];
        }

        $sumX = 0.0;
        $sumY = 0.0;
        $sumXY = 0.0;
        $sumX2 = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $x = $xs[$i];
            $y = $ys[$i];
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
            $predicted = $intercept + $slope * $xs[$i];
            $diff = $ys[$i] - $meanY;
            $ssTot += $diff * $diff;
            $resid = $ys[$i] - $predicted;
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
            'schema' => 2,
            'mode' => $this->mode,
            'fingerprint' => $this->configFingerprint(),
            'values' => $this->values,
            'valueTimes' => $this->valueTimes,
            'statsBuffer' => $this->statsBuffer,
            'statsTimes' => $this->statsTimes,
            'baselineBuffer' => $this->baselineBuffer,
            'baselineTimes' => $this->baselineTimes,
            'ema' => $this->ema,
            'prevValue' => $this->prevValue,
            'prevTime' => $this->prevTime,
            'sigfig' => $this->sigFigs,
            'sampleCount' => $this->sampleCount,
            'lastSequence' => $this->lastSequence,
            'lastTimestamp' => $this->lastTimestamp,
            'firstTimestamp' => $this->firstTimestamp,
            'warmingUp' => $this->warmingUp,
        ];
    }

    /** @param array<string, mixed> $metrics */
    public function restoreState(array $metrics): void
    {
        $restoredMode = (string)($metrics['mode'] ?? self::MODE_SAMPLE);
        if ($this->used && $this->mode !== $restoredMode) {
            throw new \RuntimeException(
                "Refusing to restore {$restoredMode}-mode state into a {$this->mode}-mode calculator",
            );
        }
        $this->mode = $restoredMode;

        $this->values = $metrics['values'] ?? [];
        $this->statsBuffer = $metrics['statsBuffer'] ?? [];
        $this->baselineBuffer = $metrics['baselineBuffer'] ?? [];
        $this->valueTimes = $metrics['valueTimes'] ?? [];
        $this->statsTimes = $metrics['statsTimes'] ?? [];
        $this->baselineTimes = $metrics['baselineTimes'] ?? [];
        $this->ema = $metrics['ema'] ?? null;
        $this->prevValue = $metrics['prevValue'] ?? null;
        $this->prevTime = $metrics['prevTime'] ?? null;
        $this->sigFigs = $metrics['sigfig'] ?? 0;
        $this->sampleCount = (int)($metrics['sampleCount'] ?? count($this->baselineBuffer));
        $this->lastSequence = $metrics['lastSequence'] ?? null;
        $this->lastTimestamp = $metrics['lastTimestamp'] ?? null;
        $this->firstTimestamp = $metrics['firstTimestamp'] ?? null;
        $this->warmingUp = (bool)($metrics['warmingUp'] ?? false);
        $this->used = true;

        foreach ([$this->values, $this->statsBuffer, $this->baselineBuffer, [$this->ema, $this->prevValue, $this->prevTime]] as $group) {
            foreach ($group as $value) {
                if ($value !== null && !is_finite((float)$value)) {
                    throw new \RuntimeException('FeatureCalculator state contains a non-finite value');
                }
            }
        }
    }
}
