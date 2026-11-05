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
use EdgeTelemetrics\AdvancedAnalytics\Finding\Evidence;
use function abs;
use function array_slice;
use function array_sum;
use function count;
use function end;
use function max;
use function min;
use function round;

/**
 * Pure statistical helper functions for analytical detectors.
 *
 * All methods are static and stateless — no instance state, no side effects.
 * Designed to be reusable across detectors and testable in isolation.
 */
class Stats
{
    /** Cadence the fixed rate thresholds were originally calibrated against. */
    const float NOMINAL_SAMPLE_SECONDS = 60.0;

    // ── Nelson Control Rules ──────────────────────────────────────────

    const int NELSON_WINDOW_SIZE = 20;
    const int NELSON_MIN_RULE1 = 2;
    const int NELSON_MIN_RULE2 = 9;
    const int NELSON_MIN_RULE3 = 7;
    const int NELSON_MIN_RULE4 = 14;
    const int NELSON_MIN_RULE5 = 2;
    const int NELSON_MIN_RULE6 = 4;
    const int NELSON_MIN_RULE7 = 15;
    const int NELSON_MIN_RULE8 = 8;

    /**
     * Nelson Rule 1: Any point beyond ±3σ from the mean.
     *
     * @param float[] $rawValues
     * @return array{strength: float, severity: int, evidence: Evidence[]}|null
     */
    public static function nelsonRule1(array $rawValues, float $mean, float $stdDev): ?array
    {
        if ($stdDev == 0 || count($rawValues) === 0) return null;
        $latest = end($rawValues);
        $deviation = abs($latest - $mean) / $stdDev;
        if ($deviation > 3.0) {
            return [
                'strength' => min(1.0, (float)round(($deviation - 3.0) / 2.0, 2)),
                'severity' => $deviation > 4.0 ? 2 : 1,
                'evidence' => [new Evidence(Feature::RAW, $latest, $mean, $mean + 3 * $stdDev)],
            ];
        }
        return null;
    }

    /**
     * Nelson Rule 2: 9+ consecutive points on the same side of the mean.
     *
     * @param float[] $rawValues
     * @return array{strength: float, severity: int, evidence: Evidence[]}|null
     */
    public static function nelsonRule2(array $rawValues, float $mean): ?array
    {
        $n = count($rawValues);
        if ($n < self::NELSON_MIN_RULE2) return null;
        $consecutive = self::countConsecutiveSameSide($rawValues, $mean);
        if ($consecutive >= self::NELSON_MIN_RULE2) {
            return [
                'strength' => min(1.0, (float)round(($consecutive - self::NELSON_MIN_RULE2) / 26.0, 2)),
                'severity' => $consecutive >= 12 ? 2 : 1,
                'evidence' => [new Evidence(Feature::RAW, (float)$consecutive, null, (float)self::NELSON_MIN_RULE2)],
            ];
        }
        return null;
    }

    /**
     * Nelson Rule 3: 6+ consecutive points continually increasing or decreasing.
     *
     * @param array<int, array{raw: float, direction: int}> $readings
     * @return array{strength: float, severity: int, evidence: Evidence[]}|null
     */
    public static function nelsonRule3(array $readings): ?array
    {
        $n = count($readings);
        if ($n < self::NELSON_MIN_RULE3) return null;

        $directions = [];
        for ($i = $n - self::NELSON_MIN_RULE3; $i < $n - 1; $i++) {
            $directions[] = $readings[$i + 1]['direction'];
        }

        $first = $directions[0];
        if ($first === 0) return null;

        $allSame = true;
        foreach ($directions as $d) {
            if ($d !== $first) { $allSame = false; break; }
        }

        if ($allSame && count($directions) >= 6) {
            return [
                'strength' => min(1.0, (float)round((count($directions) - 6) / 4.0, 2)),
                'severity' => count($directions) >= 8 ? 2 : 1,
                'evidence' => [new Evidence(Feature::DIRECTION, (float)count($directions), null, 6.0)],
            ];
        }
        return null;
    }

    /**
     * Nelson Rule 4: 14+ consecutive points alternating up and down.
     *
     * @param float[] $rawValues
     * @return array{strength: float, severity: int, evidence: Evidence[]}|null
     */
    public static function nelsonRule4(array $rawValues): ?array
    {
        $n = count($rawValues);
        if ($n < self::NELSON_MIN_RULE4) return null;
        $window = array_slice($rawValues, -self::NELSON_MIN_RULE4);
        $alternating = self::countAlternating($window);
        if ($alternating >= self::NELSON_MIN_RULE4) {
            return [
                'strength' => min(1.0, (float)round(($alternating - 14) / 6.0, 2)),
                'severity' => $alternating >= 16 ? 2 : 1,
                'evidence' => [new Evidence(Feature::RAW, (float)$alternating, null, (float)self::NELSON_MIN_RULE4)],
            ];
        }
        return null;
    }

    /**
     * Nelson Rule 5: 2+ consecutive points beyond ±2σ on the same side.
     *
     * @param float[] $rawValues
     * @return array{strength: float, severity: int, evidence: Evidence[]}|null
     */
    public static function nelsonRule5(array $rawValues, float $mean, float $stdDev): ?array
    {
        if ($stdDev == 0 || count($rawValues) < self::NELSON_MIN_RULE5) return null;
        $consecutive = self::countConsecutiveBeyondSigma($rawValues, $mean, $stdDev, 2.0);
        if ($consecutive >= self::NELSON_MIN_RULE5) {
            $latest = end($rawValues);
            return [
                'strength' => min(1.0, (float)round(($consecutive - 2) / 3.0, 2)),
                'severity' => 2,
                'evidence' => [
                    new Evidence(Feature::RAW, $latest, $mean, $mean + 2 * $stdDev),
                    new Evidence(Feature::RAW, $latest, $mean, $mean - 2 * $stdDev),
                ],
            ];
        }
        return null;
    }

    /**
     * Nelson Rule 6: 4+ consecutive points beyond ±1σ on the same side.
     *
     * @param float[] $rawValues
     * @return array{strength: float, severity: int, evidence: Evidence[]}|null
     */
    public static function nelsonRule6(array $rawValues, float $mean, float $stdDev): ?array
    {
        if ($stdDev == 0 || count($rawValues) < self::NELSON_MIN_RULE6) return null;
        $consecutive = self::countConsecutiveBeyondSigma($rawValues, $mean, $stdDev, 1.0);
        if ($consecutive >= self::NELSON_MIN_RULE6) {
            $latest = end($rawValues);
            return [
                'strength' => min(1.0, (float)round(($consecutive - 4) / 6.0, 2)),
                'severity' => 1,
                'evidence' => [
                    new Evidence(Feature::RAW, $latest, $mean, $mean + 1 * $stdDev),
                    new Evidence(Feature::RAW, $latest, $mean, $mean - 1 * $stdDev),
                ],
            ];
        }
        return null;
    }

    /**
     * Nelson Rule 7: 15+ consecutive points within ±1σ of the mean (stratification).
     *
     * @param float[] $rawValues
     * @return array{strength: float, severity: int, evidence: Evidence[]}|null
     */
    public static function nelsonRule7(array $rawValues, float $mean, float $stdDev): ?array
    {
        if ($stdDev == 0 || count($rawValues) < self::NELSON_MIN_RULE7) return null;
        $window = array_slice($rawValues, -self::NELSON_MIN_RULE7);
        $withinSigma = 0;
        foreach ($window as $v) {
            if (abs($v - $mean) <= $stdDev) { $withinSigma++; } else { break; }
        }
        if ($withinSigma >= self::NELSON_MIN_RULE7) {
            return [
                'strength' => min(1.0, (float)round(($withinSigma - 15) / 8.0, 2)),
                'severity' => 0,
                'evidence' => [new Evidence(Feature::RAW, (float)$withinSigma, null, (float)self::NELSON_MIN_RULE7)],
            ];
        }
        return null;
    }

    /**
     * Nelson Rule 8: 8+ consecutive points beyond ±1σ on alternating sides (mixture).
     *
     * @param float[] $rawValues
     * @return array{strength: float, severity: int, evidence: Evidence[]}|null
     */
    public static function nelsonRule8(array $rawValues, float $mean, float $stdDev): ?array
    {
        if ($stdDev == 0 || count($rawValues) < self::NELSON_MIN_RULE8) return null;
        $window = array_slice($rawValues, -self::NELSON_MIN_RULE8);
        $alternating = 0;
        $prevSide = 0;
        foreach ($window as $v) {
            $deviation = abs($v - $mean) / $stdDev;
            if ($deviation <= 1.0) break;
            $side = $v > $mean ? 1 : -1;
            if ($prevSide !== 0 && $side === $prevSide) break;
            $alternating++;
            $prevSide = $side;
        }
        if ($alternating >= self::NELSON_MIN_RULE8) {
            return [
                'strength' => min(1.0, (float)round(($alternating - 8) / 6.0, 2)),
                'severity' => 0,
                'evidence' => [new Evidence(Feature::RAW, (float)$alternating, null, (float)self::NELSON_MIN_RULE8)],
            ];
        }
        return null;
    }

    // ── Sequence Pattern Detection ────────────────────────────────────

    /**
     * Count trailing consecutive values on the same side of mean.
     *
     * @param float[] $values
     */
    public static function countConsecutiveSameSide(array $values, float $mean): int
    {
        $n = count($values);
        $side = $values[$n - 1] > $mean ? 1 : -1;
        $count = 0;
        for ($i = $n - 1; $i >= 0; $i--) {
            $currentSide = $values[$i] > $mean ? 1 : -1;
            if ($currentSide !== $side) break;
            $count++;
        }
        return $count;
    }

    /**
     * Count trailing consecutive values beyond N-sigma on the same side.
     *
     * @param float[] $values
     */
    public static function countConsecutiveBeyondSigma(array $values, float $mean, float $stdDev, float $sigma): int
    {
        $n = count($values);
        $side = $values[$n - 1] > $mean ? 1 : -1;
        $count = 0;
        for ($i = $n - 1; $i >= 0; $i--) {
            $deviation = abs($values[$i] - $mean) / $stdDev;
            $pointSide = $values[$i] > $mean ? 1 : -1;
            if ($deviation <= $sigma || $pointSide !== $side) break;
            $count++;
        }
        return $count;
    }

    /**
     * Count trailing alternating up/down values (oscillation).
     *
     * @param float[] $values
     */
    public static function countAlternating(array $values): int
    {
        $n = count($values);
        if ($n < 2) return 1;
        $count = 1;
        for ($i = 1; $i < $n; $i++) {
            $prevDir = $values[$i - 1] <=> $values[$i];
            if ($prevDir === 0 || ($i + 1 < $n && ($values[$i] <=> $values[$i + 1]) === $prevDir)) break;
            if ($i >= 2) {
                $prevDiff = $values[$i - 1] - $values[$i - 2];
                $currDiff = $values[$i] - $values[$i - 1];
                if (($prevDiff > 0 && $currDiff > 0) || ($prevDiff < 0 && $currDiff < 0)) break;
            }
            $count++;
        }
        return $count;
    }

    /**
     * Count trailing consecutive identical values.
     *
     * @param float[] $values
     */
    public static function countConsecutiveIdentical(array $values): int
    {
        $n = count($values);
        if ($n < 2) return 0;
        $last = $values[$n - 1];
        $count = 1;
        for ($i = $n - 2; $i >= 0; $i--) {
            if ($values[$i] == $last) { $count++; } else { break; }
        }
        return $count;
    }

    /**
     * Rescale a per-second rate onto the "per nominal sample" basis that the
     * existing detector thresholds were calibrated on.
     *
     * The canonical time-aware API reports slopes and derivatives per second;
     * legacy sample mode reports them per sample. Detectors that compare against
     * fixed thresholds need one common basis, otherwise a 60s and a 120s stream
     * score the same physical change differently. Converting with the nominal
     * interval (not the observed one) keeps the score physical: a 549s gap does
     * not inflate it the way a per-sample conversion would.
     *
     * A null interval means sample mode, where the value is already per sample.
     */
    public static function normalizeRate(
        float $rate,
        float|int|null $sampleInterval,
        float $nominalSeconds = self::NOMINAL_SAMPLE_SECONDS,
    ): float {
        return $sampleInterval === null ? $rate : $rate * $nominalSeconds;
    }

    /**
     * Range (max - min) of a values array. Empty array has range 0.
     *
     * @param float[] $values
     */
    public static function range(array $values): float
    {
        if (count($values) === 0) {
            return 0.0;
        }
        return max($values) - min($values);
    }

    /**
     * Check if values show near-zero relative change (stuck signal).
     *
     * @param float[] $values
     */
    public static function isStuck(array $values, float $threshold = 0.001): bool
    {
        $n = count($values);
        if ($n < 2) return false;
        $mean = array_sum($values) / $n;
        $range = self::range($values);
        if (abs($mean) < 0.0001) {
            return $range < $threshold;
        }
        return ($range / abs($mean)) < $threshold;
    }

    // ── Trend Analysis ────────────────────────────────────────────────

    /**
     * Fraction of direction readings matching the expected side (0..1).
     *
     * @param int[] $directions
     */
    public static function directionPersistence(float $slope, array $directions): float
    {
        $n = count($directions);
        if ($n === 0) return 0.0;
        $expectedSide = $slope > 0 ? 1 : ($slope < 0 ? -1 : 0);
        if ($expectedSide === 0) return 0.0;
        $matching = 0;
        foreach ($directions as $d) {
            if ($d === $expectedSide) $matching++;
        }
        return $matching / $n;
    }
}
