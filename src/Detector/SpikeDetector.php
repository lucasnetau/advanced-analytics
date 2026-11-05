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

use EdgeTelemetrics\AdvancedAnalytics\FeatureCalculator;
use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\Evidence;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterDefinition;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;
use function abs;
use function array_slice;
use function array_sum;
use function count;
use function max;
use function min;
use function round;

/**
 * Spike detector — detects abrupt spikes via Z-score on local buffer.
 *
 * Uses a two-phase approach: flags potential spikes, then confirms on reversion.
 * Maintains a circular buffer and pending spike state.
 */
class SpikeDetector implements DetectorInterface
{
    use TracksFindings;

    const int BUFFER_SIZE = 10;
    const float DEFAULT_SPIKE_THRESHOLD = 3.0;
    const float DEFAULT_DERIVATIVE_THRESHOLD = 0.05;

    protected float $spikeThreshold;
    protected float $derivativeThreshold;
    /** @var float[] */
    protected array $buffer = [];

    /** @var array{direction: int, value: float, mean: float, datetime: string}|null */
    protected ?array $pendingSpike = null;

    public function __construct(float $spikeThreshold = self::DEFAULT_SPIKE_THRESHOLD, float $derivativeThreshold = self::DEFAULT_DERIVATIVE_THRESHOLD)
    {
        $this->spikeThreshold = $spikeThreshold;
        $this->derivativeThreshold = $derivativeThreshold;
    }

    public static function requires(): array
    {
        return [Feature::RAW, Feature::DERIVATIVE];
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

        $this->buffer[] = (float)$raw;
        if (count($this->buffer) > self::BUFFER_SIZE) {
            $this->buffer = array_slice($this->buffer, -self::BUFFER_SIZE);
        }

        $active = $this->detect($features);
        $this->pendingSpike = null;
        $this->rememberCandidate($features);

        return $this->advanceFindings(
            $active,
            'spike',
            ['positive_spike', 'negative_spike'],
            $features->getDatetime(),
        );
    }

    public function evaluate(FeatureVector $features): array
    {
        return $this->detect($features);
    }

    /**
     * A pending spike is confirmed when the value moved back toward the mean.
     *
     * @return AnalyticalFinding[]
     */
    private function detect(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);

        if ($raw === null || $this->pendingSpike === null) {
            return [];
        }

        $raw = (float)$raw;
        $pending = $this->pendingSpike;
        $pendingValue = $pending['value'];
        $pendingMean = $pending['mean'];
        $direction = $pending['direction'];

        $movedBack = $direction > 0 ? $raw < $pendingValue : $raw > $pendingValue;
        $nearMean = abs($raw - $pendingMean) < abs($pendingValue - $pendingMean) * 0.7;

        if (!$movedBack || !$nearMean) {
            return [];
        }

        $excess = abs($pendingValue - $pendingMean) / max(FeatureCalculator::calculateStdDev($this->buffer, 6) ?? 0.0, 0.001);

        return [new AnalyticalFinding(
            detector: 'spike',
            finding: $direction > 0 ? 'positive_spike' : 'negative_spike',
            state: FindingState::PENDING, certainty: 1.0,
            strength: min(1.0, (float)round($excess / 10.0, 2)),
            evidence: [new Evidence(Feature::RAW, $pendingValue, $pendingMean, $pendingMean + $direction * abs($pendingValue - $pendingMean))],
            severity: $excess > 5.0 ? 2 : 1,
            datetime: $pending['datetime'], conditionActive: true,
        )];
    }

    private function rememberCandidate(FeatureVector $features): void
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null || count($this->buffer) < self::BUFFER_SIZE) {
            return;
        }

        $raw = (float)$raw;
        $derivative = $features->getValue(Feature::DERIVATIVE);
        $derivative = $derivative !== null ? (float)$derivative : 0.0;

        $prevBuffer = array_slice($this->buffer, 0, -1);
        $prevMean = array_sum($prevBuffer) / count($prevBuffer);
        $stdDev = FeatureCalculator::calculateStdDev($this->buffer, 6) ?? 0.0;

        if ($stdDev <= 0) {
            return;
        }

        $deviation = ($raw - $prevMean) / $stdDev;
        if (abs($deviation) < $this->spikeThreshold) {
            return;
        }

        $expectedDir = $deviation > 0 ? 1 : -1;
        $derivativeMatches = ($derivative > 0 && $expectedDir > 0) || ($derivative < 0 && $expectedDir < 0);

        if ($derivativeMatches || abs($derivative) > $this->derivativeThreshold) {
            $this->pendingSpike = [
                'direction' => $expectedDir,
                'value' => $raw,
                'mean' => $prevMean,
                'datetime' => $features->getDatetime(),
            ];
        }
    }

    public function getState(): array
    {
        return ['buffer' => $this->buffer, 'pendingSpike' => $this->pendingSpike, 'findingState' => $this->findingStateToArray()];
    }

    public function restoreState(array $state): void
    {
        $this->buffer = $state['buffer'] ?? [];
        $this->pendingSpike = $state['pendingSpike'] ?? null;
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
