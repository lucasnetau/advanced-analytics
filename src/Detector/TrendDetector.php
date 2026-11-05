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
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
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
    use TracksFindings;

    const float MIN_R2 = 0.5;
    const float STABLE_R2 = 0.3;
    const float SLOPE_THRESHOLD = 0.05;
    const int DIRECTION_WINDOW = 10;

    /** @var int[] */
    protected array $directions = [];

    public static function requires(): array
    {
        return [Feature::REGRESSION_SLOPE, Feature::REGRESSION_R2, Feature::DIRECTION, Feature::STDDEV];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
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

        return $this->advanceFindings(
            $this->detect($features),
            'trend',
            ['trending_up', 'trending_down', 'stable_trend'],
            $features->getDatetime(),
        );
    }

    public function evaluate(FeatureVector $features): array
    {
        return $this->detect($features);
    }

    /**
     * @return AnalyticalFinding[]
     */
    private function detect(FeatureVector $features): array
    {
        $slope = $features->getValue(Feature::REGRESSION_SLOPE);
        $r2 = $features->getValue(Feature::REGRESSION_R2);
        $stdDev = $features->getValue(Feature::STDDEV);

        if ($slope === null || $r2 === null) {
            return [];
        }

        $slope = Stats::normalizeRate((float)$slope, $features->getValue(Feature::SAMPLE_INTERVAL));
        $r2 = (float)$r2;
        $stdDev = $stdDev !== null ? (float)$stdDev : 1.0;
        $normSlope = $stdDev > 0.0 ? $slope / $stdDev : 0.0;
        $persistence = Stats::directionPersistence($slope, $this->directions);
        $trendScore = abs($normSlope) * $r2 * $persistence;
        $datetime = $features->getDatetime();
        $active = [];

        if ($r2 >= self::MIN_R2 && $normSlope > self::SLOPE_THRESHOLD) {
            $active[] = new AnalyticalFinding(
                detector: 'trend', finding: 'trending_up', state: FindingState::PENDING,
                certainty: $r2, strength: min(1.0, (float)round($trendScore * 10.0, 2)),
                evidence: [new Evidence(Feature::REGRESSION_SLOPE, $slope, 0.0, self::SLOPE_THRESHOLD * $stdDev), new Evidence(Feature::REGRESSION_R2, $r2, null, self::MIN_R2)],
                severity: $r2 > 0.8 && $normSlope > 0.2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        if ($r2 >= self::MIN_R2 && $normSlope < -self::SLOPE_THRESHOLD) {
            $active[] = new AnalyticalFinding(
                detector: 'trend', finding: 'trending_down', state: FindingState::PENDING,
                certainty: $r2, strength: min(1.0, (float)round($trendScore * 10.0, 2)),
                evidence: [new Evidence(Feature::REGRESSION_SLOPE, $slope, 0.0, -self::SLOPE_THRESHOLD * $stdDev), new Evidence(Feature::REGRESSION_R2, $r2, null, self::MIN_R2)],
                severity: $r2 > 0.8 && $normSlope < -0.2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        if ($r2 < self::STABLE_R2 && abs($normSlope) < self::SLOPE_THRESHOLD) {
            $active[] = new AnalyticalFinding(
                detector: 'trend', finding: 'stable_trend', state: FindingState::PENDING,
                certainty: 1.0 - $r2, strength: min(1.0, (float)round((1.0 - $r2) * (1.0 - abs($normSlope) / self::SLOPE_THRESHOLD), 2)),
                evidence: [new Evidence(Feature::REGRESSION_R2, $r2, null, self::STABLE_R2)],
                severity: 0, datetime: $datetime, conditionActive: true,
            );
        }

        return $active;
    }

    public function getState(): array
    {
        return ['directions' => $this->directions, 'findingState' => $this->findingStateToArray()];
    }

    public function restoreState(array $state): void
    {
        $this->directions = $state['directions'] ?? [];
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
