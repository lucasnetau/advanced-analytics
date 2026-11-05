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

use DateTimeImmutable;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingPolicy;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use RuntimeException;
use function array_map;

/**
 * Tracks finding state machines (pending→active→confirmed→recovering→cleared)
 * together with the condition history needed to audit them: when the condition
 * was first seen, when the current state was entered, how long it has held, and
 * how many times it has been interrupted.
 */
class FindingStateMachine
{
    public const int SCHEMA_VERSION = 2;

    /** @var array<string, FindingState> */
    protected array $states = [];

    /** @var array<string, int> */
    protected array $evaluationCounts = [];

    /** @var array<string, int> consecutive evaluations with the condition met */
    protected array $consecutiveCounts = [];

    /** @var array<string, int> number of times the condition dropped out */
    protected array $gapCounts = [];

    /** @var array<string, string|null> observation time the condition was first met */
    protected array $firstSeenAt = [];

    /** @var array<string, string|null> observation time the current state was entered */
    protected array $stateEnteredAt = [];

    /** @var array<string, string|null> observation time of the last evaluation */
    protected array $lastSeenAt = [];

    protected ?FindingPolicy $policy = null;

    public function setPolicy(?FindingPolicy $policy): self
    {
        $this->policy = $policy;
        return $this;
    }

    public function getPolicy(): ?FindingPolicy
    {
        return $this->policy;
    }

    /**
     * Run state machine on a batch of findings, return those whose state changed.
     *
     * @param AnalyticalFinding[] $findings
     * @return AnalyticalFinding[] findings with updated state
     */
    public function transition(array $findings): array
    {
        $stateChanged = [];

        foreach ($findings as $finding) {
            $key = $finding->getDetector() . ':' . $finding->getFinding();
            $oldState = $this->states[$key] ?? FindingState::UNKNOWN;
            $when = $this->timestampOf($finding);
            $active = $finding->isConditionActive();

            $this->lastSeenAt[$key] = $when;
            if ($active) {
                $this->consecutiveCounts[$key] = ($this->consecutiveCounts[$key] ?? 0) + 1;
                $this->firstSeenAt[$key] ??= $when;
            } else {
                if (isset($this->consecutiveCounts[$key]) && $this->consecutiveCounts[$key] > 0) {
                    $this->gapCounts[$key] = ($this->gapCounts[$key] ?? 0) + 1;
                }
                $this->consecutiveCounts[$key] = 0;
            }

            $elapsed = $this->elapsedInState($key, $when);
            $newState = $oldState->next(
                $active,
                $this->evaluationCounts[$key] ?? 0,
                $this->policy,
                $elapsed,
            );

            if ($oldState !== $newState) {
                $this->states[$key] = $newState;
                $this->evaluationCounts[$key] = 1;
                $this->stateEnteredAt[$key] = $when;
                $stateChanged[] = $finding
                    ->withState($newState)
                    ->withContext($this->contextFor($key, $oldState, $newState, $when, $elapsed, $active)
                        + $finding->getContext());
            } else {
                $this->evaluationCounts[$key] = ($this->evaluationCounts[$key] ?? 0) + 1;
            }
        }

        return $stateChanged;
    }

    /**
     * @return array<string, mixed>
     */
    private function contextFor(
        string $key,
        FindingState $old,
        FindingState $new,
        ?string $when,
        ?float $elapsed,
        bool $active,
    ): array {
        return [
            'previous_state' => $old->value,
            'cause' => self::cause($old, $new, $active),
            'state_entered_at' => $when,
            'condition_first_seen_at' => $this->firstSeenAt[$key] ?? null,
            'elapsed_in_state_s' => $elapsed,
            'consecutive_count' => $this->consecutiveCounts[$key] ?? 0,
            'gap_count' => $this->gapCounts[$key] ?? 0,
            'policy' => $this->policy?->toArray(),
        ];
    }

    private static function cause(FindingState $old, FindingState $new, bool $conditionActive): string
    {
        return match (true) {
            $new === FindingState::RECOVERING => 'condition_cleared',
            $new === FindingState::CLEARED && $old === FindingState::RECOVERING => 'recovery_complete',
            $new === FindingState::CLEARED => 'condition_cleared_before_active',
            $old === FindingState::RECOVERING && $new === FindingState::ACTIVE => 'condition_returned',
            default => $conditionActive ? 'condition_met' : 'condition_inactive',
        };
    }

    private function timestampOf(AnalyticalFinding $finding): ?string
    {
        return $finding->getDatetime() !== '' ? $finding->getDatetime() : null;
    }

    private function elapsedInState(string $key, ?string $now): ?float
    {
        $entered = $this->stateEnteredAt[$key] ?? null;
        if ($entered === null || $now === null) {
            return null;
        }
        try {
            return (float)(new DateTimeImmutable($now))->format('U.u')
                 - (float)(new DateTimeImmutable($entered))->format('U.u');
        } catch (\Exception) {
            return null;
        }
    }

    public function hasSeen(string $key): bool
    {
        return isset($this->states[$key]);
    }

    public function getState(string $key): ?FindingState
    {
        return $this->states[$key] ?? null;
    }

    /**
     * Full condition history for one finding key, for operational reporting.
     *
     * @return array<string, mixed>
     */
    public function getHistory(string $key): array
    {
        return [
            'state' => $this->states[$key]->value ?? null,
            'condition_first_seen_at' => $this->firstSeenAt[$key] ?? null,
            'state_entered_at' => $this->stateEnteredAt[$key] ?? null,
            'last_seen_at' => $this->lastSeenAt[$key] ?? null,
            'evaluation_count' => $this->evaluationCounts[$key] ?? 0,
            'consecutive_count' => $this->consecutiveCounts[$key] ?? 0,
            'gap_count' => $this->gapCounts[$key] ?? 0,
        ];
    }

    /** @return array<string, mixed> */
    public function serialize(): array
    {
        return [
            'schema' => self::SCHEMA_VERSION,
            'findingStates' => array_map(fn(FindingState $s) => $s->value, $this->states),
            'evaluationCounts' => $this->evaluationCounts,
            'consecutiveCounts' => $this->consecutiveCounts,
            'gapCounts' => $this->gapCounts,
            'firstSeenAt' => $this->firstSeenAt,
            'stateEnteredAt' => $this->stateEnteredAt,
            'lastSeenAt' => $this->lastSeenAt,
            'policy' => $this->policy?->toArray(),
        ];
    }

    /** @param array<string, mixed> $metrics */
    public function restore(array $metrics): void
    {
        $schema = (int)($metrics['schema'] ?? 1);
        if ($schema > self::SCHEMA_VERSION) {
            throw new RuntimeException(
                "Finding state schema {$schema} is newer than supported version " . self::SCHEMA_VERSION,
            );
        }

        $this->states = array_map(
            fn(string $v) => FindingState::from($v),
            $metrics['findingStates'] ?? [],
        );
        $this->evaluationCounts = $metrics['evaluationCounts'] ?? [];
        $this->consecutiveCounts = $metrics['consecutiveCounts'] ?? [];
        $this->gapCounts = $metrics['gapCounts'] ?? [];
        $this->firstSeenAt = $metrics['firstSeenAt'] ?? [];
        $this->stateEnteredAt = $metrics['stateEnteredAt'] ?? [];
        $this->lastSeenAt = $metrics['lastSeenAt'] ?? [];
        $this->policy = FindingPolicy::fromArray($metrics['policy'] ?? null);
    }
}
