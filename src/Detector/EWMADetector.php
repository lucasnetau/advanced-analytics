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
use EdgeTelemetrics\AdvancedAnalytics\Features\LevelSignal;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\Evidence;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
use function max;
use function min;
use function round;
use function sqrt;

/**
 * EWMA detector — detects subtle process shifts hidden by noise.
 *
 * Maintains exponentially weighted moving average and compares against control limits.
 * Each new reading updates the EWMA state.
 */
class EWMADetector implements DetectorInterface
{
    use TracksFindings;

    const float DEFAULT_ALPHA = 0.2;
    const float DEFAULT_LIMIT_MULTIPLIER = 2.5;

    protected float $alpha;
    protected float $limitMultiplier;
    protected ?float $ewma = null;

    public function __construct(float $alpha = self::DEFAULT_ALPHA, float $limitMultiplier = self::DEFAULT_LIMIT_MULTIPLIER)
    {
        $this->alpha = $alpha;
        $this->limitMultiplier = $limitMultiplier;
    }

    public static function requires(): array
    {
        return [Feature::RAW, Feature::MEAN_24H, Feature::STDDEV_24H];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null) {
            return [];
        }

        $raw = (float)$raw;

        if ($this->ewma === null) {
            $this->ewma = $raw;
        } else {
            $this->ewma = $this->alpha * $raw + (1.0 - $this->alpha) * $this->ewma;
        }

        return $this->advanceFindings($this->detect($features), 'ewma', ['ewma_high', 'ewma_low'], $features->getDatetime());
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
        $mean = $features->getValue(Feature::MEAN_24H);
        $stdDev = $features->getValue(Feature::STDDEV_24H);

        if ($mean === null || $stdDev === null || $this->ewma === null) {
            return [];
        }

        $mean = (float)$mean;
        $stdDev = (float)$stdDev;

        $ewmaStdDevFactor = sqrt($this->alpha / (2.0 - $this->alpha));
        $limitWidth = $this->limitMultiplier * $stdDev * $ewmaStdDevFactor;

        if ($limitWidth <= 0.0) {
            return [];
        }

        $upperLimit = $mean + $limitWidth;
        $lowerLimit = $mean - $limitWidth;
        $datetime = $features->getDatetime();
        $active = [];

        if ($this->ewma > $upperLimit) {
            $deviation = ($this->ewma - $mean) / ($stdDev ?: 1.0);
            $active[] = new AnalyticalFinding(
                detector: 'ewma', finding: 'ewma_high', state: FindingState::PENDING,
                certainty: 1.0,
                strength: min(1.0, max(0.0, (float)round(($this->ewma - $upperLimit) / $limitWidth, 2))),
                evidence: [new Evidence(Feature::EWMA, $this->ewma, $mean, $upperLimit)],
                severity: $deviation > $this->limitMultiplier + 1.5 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        if ($this->ewma < $lowerLimit) {
            $deviation = ($mean - $this->ewma) / ($stdDev ?: 1.0);
            $active[] = new AnalyticalFinding(
                detector: 'ewma', finding: 'ewma_low', state: FindingState::PENDING,
                certainty: 1.0,
                strength: min(1.0, max(0.0, (float)round(($lowerLimit - $this->ewma) / $limitWidth, 2))),
                evidence: [new Evidence(Feature::EWMA, $this->ewma, $mean, $lowerLimit)],
                severity: $deviation > $this->limitMultiplier + 1.5 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        return $active;
    }

    public function getEwma(): ?float
    {
        return $this->ewma;
    }

    public function getState(): array
    {
        return ['ewma' => $this->ewma, 'findingState' => $this->findingStateToArray()];
    }

    public function restoreState(array $state): void
    {
        $this->ewma = $state['ewma'] ?? null;
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
