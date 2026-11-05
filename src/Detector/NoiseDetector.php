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
    use TracksFindings;

    const float NOISE_HIGH_THRESHOLD = 2.0;
    const float NOISE_INCREASING_THRESHOLD = 1.5;

    public static function requires(): array
    {
        return [Feature::NOISE, Feature::STDDEV_24H];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        return $this->advanceFindings(
            $this->detect($features),
            'noise',
            ['noise_high', 'noise_increasing'],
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
        $active = [];

        if ($noiseRatio >= self::NOISE_HIGH_THRESHOLD) {
            $active[] = new AnalyticalFinding(
                detector: 'noise', finding: 'noise_high', state: FindingState::PENDING,
                certainty: min(1.0, (float)round($noiseRatio / (self::NOISE_HIGH_THRESHOLD * 2), 2)),
                strength: min(1.0, (float)round(($noiseRatio - 1.0) / 3.0, 2)),
                evidence: [new Evidence(Feature::NOISE, $noise, $stdDev24h, $stdDev24h * self::NOISE_HIGH_THRESHOLD), new Evidence(Feature::STDDEV_24H, $stdDev24h)],
                severity: $noiseRatio > self::NOISE_HIGH_THRESHOLD * 2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        if ($noiseRatio >= self::NOISE_INCREASING_THRESHOLD && $noiseRatio < self::NOISE_HIGH_THRESHOLD) {
            $active[] = new AnalyticalFinding(
                detector: 'noise', finding: 'noise_increasing', state: FindingState::PENDING,
                certainty: min(1.0, (float)round($noiseRatio / self::NOISE_HIGH_THRESHOLD, 2)),
                strength: min(1.0, (float)round(($noiseRatio - 1.0) / 2.0, 2)),
                evidence: [new Evidence(Feature::NOISE, $noise, $stdDev24h, $stdDev24h * self::NOISE_INCREASING_THRESHOLD)],
                severity: 0, datetime: $datetime, conditionActive: true,
            );
        }

        return $active;
    }

    public function getState(): array { return ['findingState' => $this->findingStateToArray()]; }
    public function restoreState(array $state): void { $this->restoreFindingState($state['findingState'] ?? []); }
}
