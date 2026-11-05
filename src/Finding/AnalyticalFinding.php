<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Finding;

/**
 * Immutable value object representing a single analytical finding.
 */
readonly class AnalyticalFinding
{
    /**
     * @param Evidence[] $evidence
     * @param array<string, mixed> $context transition provenance (previous_state, cause, ...)
     */
    public function __construct(
        private string $detector,
        private string $finding,
        private FindingState $state,
        private float $certainty = 1.0,
        private float $strength = 0.0,
        private array $evidence = [],
        private int $severity = 0,
        private string $datetime = '',
        private bool $conditionActive = true,
        private array $context = [],
    ) {}

    public function getDetector(): string
    {
        return $this->detector;
    }

    public function getFinding(): string
    {
        return $this->finding;
    }

    public function getState(): FindingState
    {
        return $this->state;
    }

    public function getCertainty(): float
    {
        return $this->certainty;
    }

    public function getStrength(): float
    {
        return $this->strength;
    }

    /**
     * @return Evidence[]
     */
    public function getEvidence(): array
    {
        return $this->evidence;
    }

    public function getSeverity(): int
    {
        return $this->severity;
    }

    public function getDatetime(): string
    {
        return $this->datetime;
    }

    public function isConditionActive(): bool
    {
        return $this->conditionActive;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    public function withState(FindingState $state): self
    {
        return new self(
            detector: $this->detector,
            finding: $this->finding,
            state: $state,
            certainty: $this->certainty,
            strength: $this->strength,
            evidence: $this->evidence,
            severity: $this->severity,
            datetime: $this->datetime,
            conditionActive: $this->conditionActive,
            context: $this->context,
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public function withContext(array $context): self
    {
        return new self(
            detector: $this->detector,
            finding: $this->finding,
            state: $this->state,
            certainty: $this->certainty,
            strength: $this->strength,
            evidence: $this->evidence,
            severity: $this->severity,
            datetime: $this->datetime,
            conditionActive: $this->conditionActive,
            context: $context,
        );
    }

    /**
     * Convert to array for action emission.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'detector' => $this->detector,
            'finding' => $this->finding,
            'state' => $this->state->value,
            'certainty' => $this->certainty,
            'strength' => $this->strength,
            'evidence' => array_map(fn(Evidence $e) => $e->toArray(), $this->evidence),
            'severity' => $this->severity,
            'datetime' => $this->datetime,
            'conditionActive' => $this->conditionActive,
            'context' => $this->context,
        ];
    }
}
