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

/**
 * Replaces hand-rolled seenFindings clear-emit boilerplate with FindingStateMachine.
 *
 * Detectors build active candidate findings (conditionActive=true) and call
 * advanceFindings(). The trait handles inactive placeholders, state promotion
 * (pending→active→confirmed), and recovery (recovering→cleared).
 */
trait TracksFindings
{
    protected ?FindingStateMachine $findingState = null;

    protected function findingState(): FindingStateMachine
    {
        return $this->findingState ??= new FindingStateMachine();
    }

    /**
     * Advance the finding state machine for this detector's findings.
     *
     * @param AnalyticalFinding[] $active   findings whose condition is currently met
     * @param string              $detector detector name
     * @param array<int, string>  $tracked  every finding name this detector can emit
     * @param string              $datetime
     * @return AnalyticalFinding[]          only findings whose state changed
     */
    protected function advanceFindings(array $active, string $detector, array $tracked, string $datetime): array
    {
        $byName = [];
        foreach ($active as $f) {
            $byName[$f->getFinding()] = $f;
        }

        $candidates = [];
        foreach ($tracked as $name) {
            $key = $detector . ':' . $name;
            if (isset($byName[$name])) {
                $candidates[] = $byName[$name];
            } elseif ($this->findingState()->hasSeen($key)) {
                $candidates[] = new AnalyticalFinding(
                    detector: $detector, finding: $name, state: FindingState::PENDING,
                    certainty: 1.0, strength: 0.0, evidence: [], severity: 0,
                    datetime: $datetime, conditionActive: false,
                );
            }
        }

        return $this->findingState()->transition($candidates);
    }

    /** @return array<string, mixed> */
    protected function findingStateToArray(): array
    {
        return $this->findingState?->serialize() ?? [];
    }

    /** @param array<string, mixed> $data */
    protected function restoreFindingState(array $data): void
    {
        if (isset($data['findingStates']) || isset($data['evaluationCounts'])) {
            $this->findingState = new FindingStateMachine();
            $this->findingState->restore($data);
        }
    }
}
