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
use EdgeTelemetrics\AdvancedAnalytics\Finding\EvidenceAxis;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingPolicy;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;

/**
 * Replaces hand-rolled seenFindings clear-emit boilerplate with FindingStateMachine.
 *
 * Detectors build active candidate findings (conditionActive=true) and call
 * advanceFindings(). The trait handles inactive placeholders, state promotion
 * (pending→active→confirmed), and recovery (recovering→cleared).
 *
 * Lifecycle promotion defaults to evaluation counts (legacy behaviour). Detectors
 * that want wall-clock promotion call setFindingPolicy() once at construction.
 */
trait TracksFindings
{
    protected ?FindingStateMachine $findingState = null;
    protected ?FindingPolicy $findingPolicy = null;

    /**
     * Opt into a lifecycle policy. Wall-clock policies make active/confirmed mean
     * the same physical duration regardless of sampling density.
     */
    public function setFindingPolicy(?FindingPolicy $policy): static
    {
        $this->findingPolicy = $policy;
        if ($this->findingState !== null) {
            $this->findingState->setPolicy($policy);
        }
        return $this;
    }

    public function getFindingPolicy(): ?FindingPolicy
    {
        return $this->findingPolicy ?? null;
    }

    protected function findingState(): FindingStateMachine
    {
        // The policy must be attached at creation: setFindingPolicy() is
        // normally called before any measurement, when the machine does not
        // exist yet, and a null policy silently falls back to evaluation counts.
        return $this->findingState ??= (new FindingStateMachine())->setPolicy($this->findingPolicy);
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
                $candidates[] = $this->tagged($byName[$name]);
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

    /**
     * Stamps the evidence axis and cluster so consumers can tell corroboration
     * from independent confirmation.
     */
    private function tagged(AnalyticalFinding $finding): AnalyticalFinding
    {
        $axis = EvidenceAxis::forFinding($finding->getFinding());
        if ($axis === null) {
            return $finding;
        }

        return $finding->withContext($finding->getContext() + [
            'evidence_axis' => $axis->value,
            'evidence_group' => EvidenceAxis::clusterFor($finding->getFinding()),
        ]);
    }

    /** @return array<string, mixed> */
    protected function findingStateToArray(): array
    {
        $data = $this->findingState?->serialize() ?? [];
        $data['policy'] = $this->findingPolicy?->toArray();
        return $data;
    }

    /** @param array<string, mixed> $data */
    protected function restoreFindingState(array $data): void
    {
        if (isset($data['findingStates']) || isset($data['evaluationCounts'])) {
            $this->findingState = new FindingStateMachine();
            $this->findingState->restore($data);
        }

        $restoredPolicy = FindingPolicy::fromArray($data['policy'] ?? null);
        if ($restoredPolicy !== null && $this->findingPolicy !== null) {
            if ($restoredPolicy->toArray() !== $this->findingPolicy->toArray()) {
                throw new \RuntimeException(
                    'Restored finding state was produced under a different FindingPolicy',
                );
            }
        }

        $this->findingState?->setPolicy($this->findingPolicy);
    }
}
