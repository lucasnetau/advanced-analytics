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
use function min;
use function round;

/**
 * Noise detector — measures signal stability.
 *
 * Compares short-term noise (rolling stddev) against long-term baseline stddev.
 * Elevated noise indicates failing probes, electrical interference, or process instability.
 *
 * Stateless — no instance state between evaluations.
 */
class NoiseDetector implements DetectorInterface
{
    const float NOISE_HIGH_THRESHOLD = 2.0;
    const float NOISE_INCREASING_THRESHOLD = 1.5;

    public static function requires(): array
    {
        return [Feature::NOISE, Feature::STDDEV_24H];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return true;
    }
    protected array $seenFindings = [];

    public function process(FeatureVector $features): array
    {
        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
    {
        $noise = $features->getValue(Feature::NOISE);
        $stdDev24h = $features->getValue(Feature::STDDEV_24H);

        if ($noise === null || $stdDev24h === null) {
            return [];
        }

        $noise = (float)$noise;
        $stdDev24h = (float)$stdDev24h;

        if ($stdDev24h <= 0.0) {
            return [];
        }

        $noiseRatio = $noise / $stdDev24h;
        $datetime = $features->getDatetime();
        $results = [];
        $activeFindings = [];

        // High noise
        if ($noiseRatio >= self::NOISE_HIGH_THRESHOLD) {
            $results[] = new AnalyticalFinding(
                detector: 'noise', finding: 'noise_high', state: FindingState::PENDING,
                certainty: min(1.0, (float)round($noiseRatio / (self::NOISE_HIGH_THRESHOLD * 2), 2)),
                strength: min(1.0, (float)round(($noiseRatio - 1.0) / 3.0, 2)),
                evidence: [new Evidence(Feature::NOISE, $noise, $stdDev24h, $stdDev24h * self::NOISE_HIGH_THRESHOLD), new Evidence(Feature::STDDEV_24H, $stdDev24h)],
                severity: $noiseRatio > self::NOISE_HIGH_THRESHOLD * 2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'noise_high';
        } elseif (isset($this->seenFindings['noise_high'])) {
            $results[] = new AnalyticalFinding(
                detector: 'noise', finding: 'noise_high', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        // Increasing noise
        if ($noiseRatio >= self::NOISE_INCREASING_THRESHOLD && $noiseRatio < self::NOISE_HIGH_THRESHOLD) {
            $results[] = new AnalyticalFinding(
                detector: 'noise', finding: 'noise_increasing', state: FindingState::PENDING,
                certainty: min(1.0, (float)round($noiseRatio / self::NOISE_HIGH_THRESHOLD, 2)),
                strength: min(1.0, (float)round(($noiseRatio - 1.0) / 2.0, 2)),
                evidence: [new Evidence(Feature::NOISE, $noise, $stdDev24h, $stdDev24h * self::NOISE_INCREASING_THRESHOLD)],
                severity: 0, datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'noise_increasing';
        } elseif (isset($this->seenFindings['noise_increasing'])) {
            $results[] = new AnalyticalFinding(
                detector: 'noise', finding: 'noise_increasing', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        $this->seenFindings += array_flip($activeFindings);
        return $results;
    }

    public function getState(): array { return ['seenFindings' => array_keys($this->seenFindings)]; }
    public function restoreState(array $state): void { $this->seenFindings = array_flip($state['seenFindings'] ?? []); }
}
