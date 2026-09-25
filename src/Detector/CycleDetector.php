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
use function max;
use function min;
use function round;

/**
 * Cycle detector — detects complete operating cycles by tracking transitions
 * between stable, rising and falling phases.
 *
 * Direction changes must persist for MIN_PHASE_SAMPLES before a phase is
 * committed, filtering noise flips. A cycle is a committed rise followed by a
 * committed fall; its duration, amplitude, peak and trough are recorded.
 *
 * Emits one-shot events (transition-driven only; evaluate() has nothing to
 * re-report without mutation):
 *   - cycle_started (rising committed from stable/unknown)
 *   - cycle_completed (rise → fall finished; carries duration and amplitude)
 *   - cycle_aborted (rise stalled back into stable before any fall)
 *
 * These events feed downstream detectors (RecoveryDetector, process layer).
 */
class CycleDetector implements DetectorInterface
{
    const string PHASE_UNKNOWN = 'unknown';
    const string PHASE_STABLE = 'stable';
    const string PHASE_RISING = 'rising';
    const string PHASE_FALLING = 'falling';

    const int MIN_PHASE_SAMPLES = 2;

    protected string $phase = self::PHASE_UNKNOWN;
    protected ?string $pendingPhase = null;
    protected int $pendingCount = 0;

    protected ?string $cycleStart = null;
    protected ?float $peak = null;
    protected ?float $trough = null;

    protected ?float $lastRaw = null;

    public static function requires(): array
    {
        return [Feature::RAW, Feature::DIRECTION];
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

        $raw = (float)$raw;
        $datetime = $features->getDatetime();
        $newPhase = $this->phaseLabel((int)$direction);

        if ($this->pendingPhase === $newPhase) {
            $this->pendingCount++;
        } else {
            $this->pendingPhase = $newPhase;
            $this->pendingCount = 1;
        }

        $emitted = [];
        if ($this->pendingCount >= self::MIN_PHASE_SAMPLES && $newPhase !== $this->phase) {
            $emitted = $this->commitPhase($newPhase, $raw, $this->lastRaw ?? $raw, $datetime);
            $this->phase = $newPhase;
        }

        if ($this->cycleStart !== null) {
            if ($this->phase === self::PHASE_RISING) {
                $this->peak = max($this->peak ?? $raw, $raw);
            } elseif ($this->phase === self::PHASE_FALLING) {
                $this->trough = min($this->trough ?? $raw, $raw);
            }
        }

        $this->lastRaw = $raw;

        return $emitted;
    }

    public function evaluate(FeatureVector $features): array
    {
        return [];
    }

    /**
     * Commit a phase change and emit any resulting cycle events.
     *
     * @return AnalyticalFinding[]
     */
    private function commitPhase(string $newPhase, float $raw, float $lastRaw, string $datetime): array
    {
        $old = $this->phase;
        $emitted = [];

        if ($newPhase === self::PHASE_RISING) {
            if ($this->cycleStart !== null) {
                // Fall ended — cycle complete; next cycle starts here
                $this->trough = min($this->trough ?? $lastRaw, $lastRaw);
                $emitted[] = $this->completed($raw, $datetime);
                $this->cycleStart = $datetime;
                $this->peak = $raw;
                $this->trough = $raw;
            } else {
                $this->cycleStart = $datetime;
                $this->peak = $lastRaw;
                $this->trough = $lastRaw;
                $emitted[] = new AnalyticalFinding(
                    detector: 'cycle', finding: 'cycle_started', state: FindingState::PENDING,
                    certainty: 1.0, strength: 1.0,
                    evidence: [new Evidence(Feature::RAW, $lastRaw)],
                    severity: 0, datetime: $datetime, conditionActive: true,
                );
            }
        } elseif ($newPhase === self::PHASE_FALLING) {
            if ($old === self::PHASE_RISING) {
                $this->peak = max($this->peak ?? $lastRaw, $lastRaw);
            }
        } else { // stable
            if ($old === self::PHASE_RISING && $this->cycleStart !== null) {
                $emitted[] = new AnalyticalFinding(
                    detector: 'cycle', finding: 'cycle_aborted', state: FindingState::PENDING,
                    certainty: 1.0, strength: 1.0,
                    evidence: [new Evidence(Feature::RAW, $this->peak ?? $raw)],
                    severity: 0, datetime: $datetime, conditionActive: true,
                );
                $this->clearCycle();
            } elseif ($old === self::PHASE_FALLING && $this->cycleStart !== null) {
                $this->trough = min($this->trough ?? $lastRaw, $lastRaw);
                $emitted[] = $this->completed($raw, $datetime);
                $this->clearCycle();
            }
        }

        return $emitted;
    }

    private function completed(float $raw, string $datetime): AnalyticalFinding
    {
        $duration = $this->elapsedSeconds($this->cycleStart ?? $datetime, $datetime);
        $amplitude = ($this->peak ?? $raw) - ($this->trough ?? $raw);

        return new AnalyticalFinding(
            detector: 'cycle', finding: 'cycle_completed', state: FindingState::PENDING,
            certainty: 1.0, strength: 1.0,
            evidence: [
                new Evidence(Feature::RAW, (float)round($duration, 2), units: 's'),
                new Evidence(Feature::RAW, $amplitude),
            ],
            severity: 0, datetime: $datetime, conditionActive: true,
        );
    }

    private function clearCycle(): void
    {
        $this->cycleStart = null;
        $this->peak = null;
        $this->trough = null;
    }

    private function phaseLabel(int $direction): string
    {
        return match ($direction) {
            1 => self::PHASE_RISING,
            -1 => self::PHASE_FALLING,
            default => self::PHASE_STABLE,
        };
    }

    private function elapsedSeconds(string $start, string $end): float
    {
        if ($start === '' || $end === '') {
            return 0.0;
        }
        return (float)(new \DateTimeImmutable($end))->format('U.u')
             - (float)(new \DateTimeImmutable($start))->format('U.u');
    }

    public function getState(): array
    {
        return [
            'phase' => $this->phase,
            'pendingPhase' => $this->pendingPhase,
            'pendingCount' => $this->pendingCount,
            'cycleStart' => $this->cycleStart,
            'peak' => $this->peak,
            'trough' => $this->trough,
            'lastRaw' => $this->lastRaw,
        ];
    }

    public function restoreState(array $state): void
    {
        $this->phase = $state['phase'] ?? self::PHASE_UNKNOWN;
        $this->pendingPhase = $state['pendingPhase'] ?? null;
        $this->pendingCount = $state['pendingCount'] ?? 0;
        $this->cycleStart = $state['cycleStart'] ?? null;
        $this->peak = $state['peak'] ?? null;
        $this->trough = $state['trough'] ?? null;
        $this->lastRaw = $state['lastRaw'] ?? null;
    }
}
