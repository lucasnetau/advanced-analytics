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
use function array_filter;
use function array_values;
use function count;
use function min;
use function round;

/**
 * State timing detector — measures time-in-state and transition rates for
 * binary, enumerated and categorical parameters.
 *
 * The only detector covering non-numeric parameters: every other detector
 * gates on Continuous|Discrete, leaving door, switch and state sensors with
 * zero detection coverage.
 *
 * Emits:
 *   - state_timeout (persistent, current state held longer than configured max)
 *   - rapid_transitions (persistent, more transitions per hour than configured max)
 *
 * These are the generic building blocks for process-layer detectors such as
 * CompressorDutyDetector (HighDutyCycle, ShortCycling).
 */
class StateTimingDetector implements DetectorInterface
{
    use TracksFindings;

    const float DEFAULT_MAX_STATE_DURATION = 3600.0;
    const float DEFAULT_MAX_TRANSITIONS_PER_HOUR = 12.0;
    const float TRANSITION_WINDOW_SECONDS = 3600.0;

    protected float $maxStateDuration;
    protected float $maxTransitionsPerHour;

    protected ?string $currentState = null;
    protected ?string $stateEntry = null;
    /** @var string[] datetimes of recent state transitions (last hour only) */
    protected array $transitionTimes = [];

    public function __construct(
        float $maxStateDuration = self::DEFAULT_MAX_STATE_DURATION,
        float $maxTransitionsPerHour = self::DEFAULT_MAX_TRANSITIONS_PER_HOUR,
    ) {
        $this->maxStateDuration = $maxStateDuration;
        $this->maxTransitionsPerHour = $maxTransitionsPerHour;
    }

    public static function requires(): array
    {
        return [Feature::RAW];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return $parameter->type === ParameterType::Binary
            || $parameter->type === ParameterType::Enumerated
            || $parameter->type === ParameterType::Categorical;
    }

    public function process(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        if ($raw === null) {
            return [];
        }

        $stateKey = (string)$raw;
        $datetime = $features->getDatetime();

        if ($this->currentState === null) {
            $this->currentState = $stateKey;
            $this->stateEntry = $datetime;
            return [];
        }

        if ($stateKey !== $this->currentState) {
            $this->currentState = $stateKey;
            $this->stateEntry = $datetime;
            $this->transitionTimes[] = $datetime;
            $cutoff = $this->seconds($datetime) - self::TRANSITION_WINDOW_SECONDS;
            $this->transitionTimes = array_values(array_filter(
                $this->transitionTimes,
                fn(string $t) => $this->seconds($t) >= $cutoff,
            ));
        }

        return $this->advanceFindings(
            $this->detect($features),
            'state_timing',
            ['state_timeout', 'rapid_transitions'],
            $datetime,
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
        if ($this->currentState === null || $this->stateEntry === null) {
            return [];
        }

        $datetime = $features->getDatetime();
        $active = [];

        // Time in current state
        $elapsed = $this->seconds($datetime) - $this->seconds($this->stateEntry);
        if ($elapsed > $this->maxStateDuration) {
            $active[] = new AnalyticalFinding(
                detector: 'state_timing', finding: 'state_timeout', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, (float)round($elapsed / ($this->maxStateDuration * 2), 2)),
                evidence: [new Evidence(Feature::RAW, (float)round($elapsed, 2), $this->maxStateDuration, units: 's')],
                severity: $elapsed > $this->maxStateDuration * 2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        // Transitions in the last hour
        $cutoff = $this->seconds($datetime) - self::TRANSITION_WINDOW_SECONDS;
        $recent = count(array_filter($this->transitionTimes, fn(string $t) => $this->seconds($t) >= $cutoff));
        if ($recent > $this->maxTransitionsPerHour) {
            $active[] = new AnalyticalFinding(
                detector: 'state_timing', finding: 'rapid_transitions', state: FindingState::PENDING,
                certainty: 1.0, strength: min(1.0, (float)round($recent / ($this->maxTransitionsPerHour * 2), 2)),
                evidence: [new Evidence(Feature::RAW, (float)$recent, $this->maxTransitionsPerHour)],
                severity: $recent > $this->maxTransitionsPerHour * 2 ? 2 : 1,
                datetime: $datetime, conditionActive: true,
            );
        }

        return $active;
    }

    private function seconds(string $datetime): float
    {
        if ($datetime === '') {
            return 0.0;
        }
        return (float)(new \DateTimeImmutable($datetime))->format('U.u');
    }

    public function getState(): array
    {
        return [
            'currentState' => $this->currentState,
            'stateEntry' => $this->stateEntry,
            'transitionTimes' => $this->transitionTimes,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->currentState = $state['currentState'] ?? null;
        $this->stateEntry = $state['stateEntry'] ?? null;
        $this->transitionTimes = $state['transitionTimes'] ?? [];
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
