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
use function abs;
use function array_slice;
use function array_sum;
use function count;
use function max;
use function min;
use function round;

/**
 * Oscillation detector — detects repeated alternating behaviour around an operating point.
 *
 * Tracks direction reversals in a rolling window. When enough reversals occur
 * with consistent amplitude, the parameter is oscillating.
 */
class OscillationDetector implements DetectorInterface
{
    use TracksFindings;

    const int DEFAULT_MIN_REVERSALS = 4;
    const int DEFAULT_WINDOW_SIZE = 30;
    const float DEFAULT_MIN_AMPLITUDE_RATIO = 0.5;

    protected int $minReversals;
    protected int $windowSize;
    protected float $minAmplitudeRatio;

    /** @var array<int, array{value: float, direction: int, datetime: string}> */
    protected array $buffer = [];

    public function __construct(
        int $minReversals = self::DEFAULT_MIN_REVERSALS,
        int $windowSize = self::DEFAULT_WINDOW_SIZE,
        float $minAmplitudeRatio = self::DEFAULT_MIN_AMPLITUDE_RATIO,
    ) {
        $this->minReversals = $minReversals;
        $this->windowSize = $windowSize;
        $this->minAmplitudeRatio = $minAmplitudeRatio;
    }

    public static function requires(): array
    {
        return [Feature::RAW, Feature::DIRECTION, Feature::STDDEV];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        $direction = $features->getValue(Feature::DIRECTION);

        if ($raw === null || $direction === null) {
            return [];
        }

        $this->buffer[] = [
            'value' => (float)$raw,
            'direction' => (int)$direction,
            'datetime' => $features->getDatetime(),
        ];

        if (count($this->buffer) > $this->windowSize) {
            $this->buffer = array_slice($this->buffer, -$this->windowSize);
        }

        return $this->advanceFindings(
            $this->detect($features) ?? [],
            'oscillation',
            ['oscillation_active'],
            $features->getDatetime(),
        );
    }

    public function evaluate(FeatureVector $features): array
    {
        return $this->detect($features) ?? [];
    }

    /**
     * Null means "not enough history to judge yet" — no lifecycle transition.
     *
     * @return AnalyticalFinding[]|null
     */
    private function detect(FeatureVector $features): ?array
    {
        $stddev = $features->getValue(Feature::STDDEV);
        $datetime = $features->getDatetime();

        if (count($this->buffer) < $this->minReversals * 2) {
            return null;
        }

        $stddev = $stddev !== null ? (float)$stddev : 0.0;

        // Count direction reversals and measure periods/amplitude
        $reversals = 0;
        $reversalTimes = [];
        $peaks = [];
        $troughs = [];
        $prevDir = 0;

        for ($i = 0; $i < count($this->buffer); $i++) {
            $dir = $this->buffer[$i]['direction'];
            if ($dir === 0) {
                continue;
            }
            if ($prevDir !== 0 && $dir !== $prevDir) {
                $reversals++;
                $reversalTimes[] = $this->buffer[$i]['datetime'];
                if ($prevDir > 0) {
                    $peaks[] = $this->buffer[$i - 1]['value'];
                } else {
                    $troughs[] = $this->buffer[$i - 1]['value'];
                }
            }
            $prevDir = $dir;
        }

        if ($reversals < $this->minReversals) {
            return [];
        }

        // Measure amplitude
        $allExtrema = array_merge($peaks, $troughs);
        if (count($allExtrema) < 2) {
            return [];
        }

        $amplitude = max($allExtrema) - min($allExtrema);
        $amplitudeRatio = $stddev > 0.0 ? $amplitude / $stddev : 0.0;

        if ($amplitudeRatio < $this->minAmplitudeRatio) {
            return [];
        }

        // Measure average period (seconds between reversals)
        $periods = [];
        for ($i = 1; $i < count($reversalTimes); $i++) {
            $t1 = (float)(new \DateTimeImmutable($reversalTimes[$i - 1]))->format('U.u');
            $t2 = (float)(new \DateTimeImmutable($reversalTimes[$i]))->format('U.u');
            $periods[] = $t2 - $t1;
        }
        $avgPeriod = count($periods) > 0 ? array_sum($periods) / count($periods) : 0.0;

        $active = [];
        $active[] = new AnalyticalFinding(
            detector: 'oscillation',
            finding: 'oscillation_active',
            state: FindingState::PENDING,
            certainty: min(1.0, (float)round($reversals / ($this->minReversals * 2), 2)),
            strength: min(1.0, (float)round($amplitudeRatio / 2.0, 2)),
            evidence: [
                new Evidence(Feature::RAW, $amplitude, null, $this->minAmplitudeRatio * $stddev),
                new Evidence(Feature::DIRECTION, (float)$reversals, null, (float)$this->minReversals),
            ],
            severity: $amplitudeRatio > 2.0 ? 2 : 1,
            datetime: $datetime,
            conditionActive: true,
        );

        return $active;
    }

    public function getState(): array
    {
        return [
            'buffer' => $this->buffer,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->buffer = $state['buffer'] ?? [];
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
