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
use function abs;
use function min;
use function round;

/**
 * Drift detector — detects long-term baseline movement.
 *
 * Compares short-term mean against long-term baseline mean.
 * Sustained offset indicates sensor calibration drift or gradual efficiency loss.
 *
 * Stateless.
 */
class DriftDetector implements DetectorInterface
{
    const float DRIFT_THRESHOLD = 0.02;

    protected array $seenFindings = [];

    public static function requires(): array
    {
        return [Feature::MEAN, Feature::MEAN_24H, Feature::STDDEV_24H];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return true;
    }

    public function process(FeatureVector $features): array
    {
        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
    {
        $mean = $features->getValue(Feature::MEAN);
        $mean24h = $features->getValue(Feature::MEAN_24H);
        $stdDev24h = $features->getValue(Feature::STDDEV_24H);

        if ($mean === null || $mean24h === null || $stdDev24h === null) {
            return [];
        }

        $mean = (float)$mean;
        $mean24h = (float)$mean24h;
        $stdDev24h = (float)$stdDev24h;

        if ($mean24h == 0.0 || $stdDev24h == 0.0) {
            return [];
        }

        $deviation = ($mean - $mean24h) / abs($mean24h);
        $absDeviation = abs($deviation);
        $activeFindings = [];

        if ($absDeviation > self::DRIFT_THRESHOLD) {
            $activeFindings[] = 'baseline_drifting';
        }

        $results = [];
        foreach ($activeFindings as $f) {
            $results[] = new AnalyticalFinding(
                detector: 'drift', finding: $f, state: FindingState::PENDING,
                certainty: min(1.0, (float)round($absDeviation / (self::DRIFT_THRESHOLD * 3), 2)),
                strength: min(1.0, (float)round($absDeviation / (self::DRIFT_THRESHOLD * 5), 2)),
                evidence: [new Evidence(Feature::MEAN, $mean, $mean24h, $mean24h + $stdDev24h * 2), new Evidence(Feature::MEAN_24H, $mean24h)],
                severity: $absDeviation > self::DRIFT_THRESHOLD * 3 ? 2 : 1,
                datetime: $features->getDatetime(), conditionActive: true,
            );
        }

        foreach ($this->seenFindings as $f => $v) {
            if (!in_array($f, $activeFindings, true)) {
                $results[] = new AnalyticalFinding(
                    detector: 'drift', finding: $f, state: FindingState::CLEARED,
                    certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                    datetime: $features->getDatetime(), conditionActive: false,
                );
            }
        }

        $this->seenFindings += array_flip($activeFindings);
        return $results;
    }

    public function getState(): array { return ['seenFindings' => array_keys($this->seenFindings)]; }
    public function restoreState(array $state): void { $this->seenFindings = array_flip($state['seenFindings'] ?? []); }
}
