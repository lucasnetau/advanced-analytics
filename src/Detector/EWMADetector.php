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
    const float DEFAULT_ALPHA = 0.2;
    const float DEFAULT_LIMIT_MULTIPLIER = 2.5;

    protected float $alpha;
    protected float $limitMultiplier;
    protected ?float $ewma = null;
    protected array $seenFindings = [];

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
        return true;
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

        return $this->evaluate($features);
    }

    public function evaluate(FeatureVector $features): array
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
        $results = [];
        $datetime = $features->getDatetime();
        $activeFindings = [];

        // High
        if ($this->ewma > $upperLimit) {
            $deviation = ($this->ewma - $mean) / ($stdDev ?: 1.0);
            $results[] = new AnalyticalFinding(
                detector: 'ewma', finding: 'ewma_high', state: FindingState::PENDING,
                certainty: 1.0,
                strength: min(1.0, max(0.0, (float)round(($this->ewma - $upperLimit) / $limitWidth, 2))),
                evidence: [new Evidence(Feature::EWMA, $this->ewma, $mean, $upperLimit)],
                severity: $deviation > $this->limitMultiplier + 1.5 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'ewma_high';
        } elseif (isset($this->seenFindings['ewma_high'])) {
            $results[] = new AnalyticalFinding(
                detector: 'ewma', finding: 'ewma_high', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        // Low
        if ($this->ewma < $lowerLimit) {
            $deviation = ($mean - $this->ewma) / ($stdDev ?: 1.0);
            $results[] = new AnalyticalFinding(
                detector: 'ewma', finding: 'ewma_low', state: FindingState::PENDING,
                certainty: 1.0,
                strength: min(1.0, max(0.0, (float)round(($lowerLimit - $this->ewma) / $limitWidth, 2))),
                evidence: [new Evidence(Feature::EWMA, $this->ewma, $mean, $lowerLimit)],
                severity: $deviation > $this->limitMultiplier + 1.5 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
            $activeFindings[] = 'ewma_low';
        } elseif (isset($this->seenFindings['ewma_low'])) {
            $results[] = new AnalyticalFinding(
                detector: 'ewma', finding: 'ewma_low', state: FindingState::CLEARED,
                certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                datetime: $datetime, conditionActive: false,
            );
        }

        $this->seenFindings += array_flip($activeFindings);
        return $results;
    }

    public function getEwma(): ?float
    {
        return $this->ewma;
    }

    public function getState(): array
    {
        return ['ewma' => $this->ewma, 'seenFindings' => array_keys($this->seenFindings)];
    }

    public function restoreState(array $state): void
    {
        $this->ewma = $state['ewma'] ?? null;
        $this->seenFindings = array_flip($state['seenFindings'] ?? []);
    }
}
