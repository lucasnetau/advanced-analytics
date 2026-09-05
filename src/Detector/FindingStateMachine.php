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

use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use function array_map;

/**
 * Tracks finding state machines (pending→active→confirmed→recovering→cleared).
 *
 * Used by Rule wrappers to avoid duplicating state machine boilerplate.
 */
class FindingStateMachine
{
    /** @var array<string, FindingState> */
    protected array $states = [];

    /** @var array<string, int> */
    protected array $evaluationCounts = [];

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
            $newState = $oldState->next($finding->isConditionActive(), $this->evaluationCounts[$key] ?? 0);

            if ($oldState !== $newState) {
                $this->states[$key] = $newState;
                $this->evaluationCounts[$key] = 1;
                $stateChanged[] = $finding->withState($newState);
            } else {
                $this->evaluationCounts[$key] = ($this->evaluationCounts[$key] ?? 0) + 1;
            }
        }

        return $stateChanged;
    }

    public function hasSeen(string $key): bool
    {
        return isset($this->states[$key]);
    }

    public function getState(string $key): ?FindingState
    {
        return $this->states[$key] ?? null;
    }

    /** @return array<string, mixed> */
    public function serialize(): array
    {
        return [
            'findingStates' => array_map(fn(FindingState $s) => $s->value, $this->states),
            'evaluationCounts' => $this->evaluationCounts,
        ];
    }

    /** @param array<string, mixed> $metrics */
    public function restore(array $metrics): void
    {
        $this->states = array_map(
            fn(string $v) => FindingState::from($v),
            $metrics['findingStates'] ?? [],
        );
        $this->evaluationCounts = $metrics['evaluationCounts'] ?? [];
    }
}
