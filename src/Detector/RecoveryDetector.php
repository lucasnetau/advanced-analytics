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
use function min;
use function round;

/**
 * Recovery detector — measures time for a parameter to return to its operating band after an excursion.
 *
 * State machine: IDLE → EXCURSION → RECOVERING → IDLE
 *   - IDLE → EXCURSION: value moves outside operating band
 *   - EXCURSION → RECOVERING: value starts moving back toward band
 *   - RECOVERING → IDLE: value returns inside band (recovery completed)
 *   - RECOVERING → FAILED: recovery takes too long (timeout)
 *
 * Emits:
 *   - recovery_active (persistent, via FindingStateMachine)
 *   - recovery_slow (persistent, when recovery exceeds slow threshold)
 *   - recovery_failed (persistent, when recovery times out)
 *   - recovery_completed (one-shot, PENDING)
 */
class RecoveryDetector implements DetectorInterface
{
    use TracksFindings;

    const string STATE_IDLE = 'idle';
    const string STATE_EXCURSION = 'excursion';
    const string STATE_RECOVERING = 'recovering';

    const float DEFAULT_SLOW_THRESHOLD = 600.0;
    const float DEFAULT_FAILURE_TIMEOUT = 1800.0;

    protected float $lowerLimit;
    protected float $upperLimit;
    protected float $slowThreshold;
    protected float $failureTimeout;

    protected string $state = self::STATE_IDLE;
    protected ?string $excursionStart = null;
    protected ?string $recoveryStart = null;
    protected ?float $excursionValue = null;
    /** @var AnalyticalFinding[] */
    protected array $oneShotFindings = [];

    public function __construct(
        float $lowerLimit,
        float $upperLimit,
        float $slowThreshold = self::DEFAULT_SLOW_THRESHOLD,
        float $failureTimeout = self::DEFAULT_FAILURE_TIMEOUT,
    ) {
        $this->lowerLimit = $lowerLimit;
        $this->upperLimit = $upperLimit;
        $this->slowThreshold = $slowThreshold;
        $this->failureTimeout = $failureTimeout;
    }

    public static function requires(): array
    {
        return [Feature::RAW, Feature::DIRECTION, Feature::DERIVATIVE];
    }

    public static function supports(ParameterDefinition $parameter): bool
    {
        return ($parameter->type === ParameterType::Continuous || $parameter->type === ParameterType::Discrete)
            && ($parameter->valueDomain === ValueDomain::Numeric || $parameter->valueDomain === ValueDomain::Percentage);
    }

    public function process(FeatureVector $features): array
    {
        $this->oneShotFindings = [];
        return $this->step($features);
    }

    /**
     * Recovery is an inherently event-driven state machine: each call advances
     * excursion→recovering and consumes any one-shot event, so there is nothing
     * to report without mutating. Introspection lives in getState().
     *
     * @return array<int, AnalyticalFinding>
     */
    public function evaluate(FeatureVector $features): array
    {
        return [];
    }

    /**
     * @return array<int, AnalyticalFinding>
     */
    private function step(FeatureVector $features): array
    {
        $raw = $features->getValue(Feature::RAW);
        $direction = $features->getValue(Feature::DIRECTION);
        $derivative = $features->getValue(Feature::DERIVATIVE);

        if ($raw === null) {
            return [];
        }

        $raw = (float)$raw;
        $direction = $direction !== null ? (int)$direction : 0;
        $derivative = $derivative !== null ? (float)$derivative : 0.0;
        $datetime = $features->getDatetime();

        $outside = $raw < $this->lowerLimit || $raw > $this->upperLimit;
        $movingTowardBand = $this->isMovingTowardBand($raw, $direction, $derivative);

        $active = [];

        switch ($this->state) {
            case self::STATE_IDLE:
                if ($outside) {
                    $this->state = self::STATE_EXCURSION;
                    $this->excursionStart = $datetime;
                    $this->excursionValue = $raw;
                }
                break;

            case self::STATE_EXCURSION:
                if (!$outside) {
                    // Brief excursion — back inside band already
                    $this->state = self::STATE_IDLE;
                    $this->excursionStart = null;
                    $this->excursionValue = null;
                    break;
                }
                if ($movingTowardBand) {
                    $this->state = self::STATE_RECOVERING;
                    $this->recoveryStart = $datetime;
                }
                break;

            case self::STATE_RECOVERING:
                if (!$outside) {
                    // Recovery completed
                    $recoveryDuration = $this->elapsedSeconds($this->recoveryStart ?? $datetime, $datetime);

                    $this->oneShotFindings[] = new AnalyticalFinding(
                        detector: 'recovery',
                        finding: 'recovery_completed',
                        state: FindingState::PENDING,
                        certainty: 1.0,
                        strength: 1.0,
                        evidence: [new Evidence(Feature::RAW, $recoveryDuration)],
                        severity: $recoveryDuration > $this->slowThreshold ? 1 : 0,
                        datetime: $datetime,
                        conditionActive: true,
                    );

                    $this->state = self::STATE_IDLE;
                    $this->excursionStart = null;
                    $this->recoveryStart = null;
                    $this->excursionValue = null;
                    break;
                }

                // Check for slow recovery
                $recoveryElapsed = $this->elapsedSeconds($this->recoveryStart ?? $datetime, $datetime);
                if ($recoveryElapsed > $this->slowThreshold) {
                    $active[] = new AnalyticalFinding(
                        detector: 'recovery',
                        finding: 'recovery_slow',
                        state: FindingState::PENDING,
                        certainty: 1.0,
                        strength: min(1.0, (float)round($recoveryElapsed / $this->failureTimeout, 2)),
                        evidence: [new Evidence(Feature::RAW, $recoveryElapsed, $this->slowThreshold)],
                        severity: 1,
                        datetime: $datetime,
                        conditionActive: true,
                    );
                }

                // Check for failure
                if ($recoveryElapsed > $this->failureTimeout) {
                    $active[] = new AnalyticalFinding(
                        detector: 'recovery',
                        finding: 'recovery_failed',
                        state: FindingState::PENDING,
                        certainty: 1.0,
                        strength: 1.0,
                        evidence: [new Evidence(Feature::RAW, $recoveryElapsed, $this->failureTimeout)],
                        severity: 2,
                        datetime: $datetime,
                        conditionActive: true,
                    );
                }
                break;
        }

        // recovery_active: persistent condition while in excursion or recovering
        $recoveryActiveActive = $this->state !== self::STATE_IDLE;
        $active[] = new AnalyticalFinding(
            detector: 'recovery',
            finding: 'recovery_active',
            state: FindingState::PENDING,
            certainty: 1.0,
            strength: $recoveryActiveActive ? 1.0 : 0.0,
            evidence: $recoveryActiveActive ? [new Evidence(Feature::RAW, $raw)] : [],
            severity: 0,
            datetime: $datetime,
            conditionActive: $recoveryActiveActive,
        );

        // Emit one-shot findings directly
        $results = $this->oneShotFindings;

        // Feed persistent findings through state machine
        $stateChanged = $this->advanceFindings(
            $active,
            'recovery',
            ['recovery_active', 'recovery_slow', 'recovery_failed'],
            $datetime,
        );

        return array_merge($results, $stateChanged);
    }

    private function isMovingTowardBand(float $raw, int $direction, float $derivative): bool
    {
        if ($raw < $this->lowerLimit) {
            return $direction > 0 || $derivative > 0;
        }
        if ($raw > $this->upperLimit) {
            return $direction < 0 || $derivative < 0;
        }
        return false;
    }

    private function elapsedSeconds(string $start, string $end): float
    {
        return (float)(new \DateTimeImmutable($end))->format('U.u')
             - (float)(new \DateTimeImmutable($start))->format('U.u');
    }

    public function getState(): array
    {
        return [
            'state' => $this->state,
            'excursionStart' => $this->excursionStart,
            'recoveryStart' => $this->recoveryStart,
            'excursionValue' => $this->excursionValue,
            'findingState' => $this->findingStateToArray(),
        ];
    }

    public function restoreState(array $state): void
    {
        $this->state = $state['state'] ?? self::STATE_IDLE;
        $this->excursionStart = $state['excursionStart'] ?? null;
        $this->recoveryStart = $state['recoveryStart'] ?? null;
        $this->excursionValue = $state['excursionValue'] ?? null;
        $this->restoreFindingState($state['findingState'] ?? []);
    }
}
