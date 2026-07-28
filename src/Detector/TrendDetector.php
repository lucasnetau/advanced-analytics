<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Detector;

use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\Evidence;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Stats;
use function abs;
use function array_slice;
use function count;
use function min;
use function round;

/**
 * Trend detector — detects sustained upward/downward trends or stable periods.
 *
 * Maintains a direction history for persistence calculation.
 */
class TrendDetector implements DetectorInterface
{
    const float MIN_R2 = 0.5;
    const float STABLE_R2 = 0.3;
    const float SLOPE_THRESHOLD = 0.05;
    const int DIRECTION_WINDOW = 10;

    protected array $directions = [];
    protected array $seenFindings = [];

    public static function requires(): array
    {
        return [Feature::REGRESSION_SLOPE, Feature::REGRESSION_R2, Feature::DIRECTION, Feature::STDDEV];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return true;
    }

    public function process(FeatureVector $features): array
    {
        $direction = $features->getValue(Feature::DIRECTION);
        if ($direction === null) {
            return [];
        }

        $this->directions[] = (int)$direction;
        if (count($this->directions) > self::DIRECTION_WINDOW) {
            $this->directions = array_slice($this->directions, -self::DIRECTION_WINDOW);
        }

        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
    {
        $slope = $features->getValue(Feature::REGRESSION_SLOPE);
        $r2 = $features->getValue(Feature::REGRESSION_R2);
        $stdDev = $features->getValue(Feature::STDDEV);

        if ($slope === null || $r2 === null) {
            return [];
        }

        $slope = (float)$slope;
        $r2 = (float)$r2;
        $stdDev = $stdDev !== null ? (float)$stdDev : 1.0;
        $normSlope = $stdDev > 0.0 ? $slope / $stdDev : 0.0;
        $persistence = Stats::directionPersistence($slope, $this->directions);
        $trendScore = abs($normSlope) * $r2 * $persistence;
        $results = [];
        $datetime = $features->getDatetime();
        $activeFindings = [];

        // Up
        if ($r2 >= self::MIN_R2 && $normSlope > self::SLOPE_THRESHOLD) {
            $results[] = new AnalyticalFinding(
                detector: 'trend', finding: 'trending_up', state: FindingState::PENDING,
                certainty: $r2, strength: min(1.0, (float)round($trendScore * 10.0, 2)),
                evidence: [new Evidence(Feature::REGRESSION_SLOPE, $slope, 0.0, self::SLOPE_THRESHOLD * $stdDev), new Evidence(Feature::REGRESSION_R2, $r2, null, self::MIN_R2)],
                severity: $r2 > 0.8 && $normSlope > 0.2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'trending_up';
        } elseif (isset($this->seenFindings['trending_up'])) {
            $results[] = new AnalyticalFinding(
                detector: 'trend', finding: 'trending_up', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        // Down
        if ($r2 >= self::MIN_R2 && $normSlope < -self::SLOPE_THRESHOLD) {
            $results[] = new AnalyticalFinding(
                detector: 'trend', finding: 'trending_down', state: FindingState::PENDING,
                certainty: $r2, strength: min(1.0, (float)round($trendScore * 10.0, 2)),
                evidence: [new Evidence(Feature::REGRESSION_SLOPE, $slope, 0.0, -self::SLOPE_THRESHOLD * $stdDev), new Evidence(Feature::REGRESSION_R2, $r2, null, self::MIN_R2)],
                severity: $r2 > 0.8 && $normSlope < -0.2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'trending_down';
        } elseif (isset($this->seenFindings['trending_down'])) {
            $results[] = new AnalyticalFinding(
                detector: 'trend', finding: 'trending_down', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        // Stable
        if ($r2 < self::STABLE_R2 && abs($normSlope) < self::SLOPE_THRESHOLD) {
            $results[] = new AnalyticalFinding(
                detector: 'trend', finding: 'stable_trend', state: FindingState::PENDING,
                certainty: 1.0 - $r2, strength: min(1.0, (float)round((1.0 - $r2) * (1.0 - abs($normSlope) / self::SLOPE_THRESHOLD), 2)),
                evidence: [new Evidence(Feature::REGRESSION_R2, $r2, null, self::STABLE_R2)],
                severity: 0, datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'stable_trend';
        } elseif (isset($this->seenFindings['stable_trend'])) {
            $results[] = new AnalyticalFinding(
                detector: 'trend', finding: 'stable_trend', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        $this->seenFindings += array_flip($activeFindings);
        return $results;
    }

    public function getState(): array
    {
        return ['directions' => $this->directions, 'seenFindings' => array_keys($this->seenFindings)];
    }

    public function restoreState(array $state): void
    {
        $this->directions = $state['directions'] ?? [];
        $this->seenFindings = array_flip($state['seenFindings'] ?? []);
    }
}
