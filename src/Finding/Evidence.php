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

use EdgeTelemetrics\AdvancedAnalytics\Features\Feature;

/**
 * Typed evidence from a detector observation.
 * Replaces raw arrays with structured, machine-readable evidence.
 */
readonly class Evidence
{
    /**
     * @param array<string, mixed>|null $context optional provenance (side, duration_s, model version, ...)
     */
    public function __construct(
        private Feature $feature,
        private float|int $observed,
        private float|int|null $expected = null,
        private float|int|null $threshold = null,
        private float $weight = 1.0,
        private ?string $units = null,
        private ?array $context = null,
    ) {}

    public function getFeature(): Feature
    {
        return $this->feature;
    }

    public function getObserved(): float|int
    {
        return $this->observed;
    }

    public function getExpected(): float|int|null
    {
        return $this->expected;
    }

    public function getThreshold(): float|int|null
    {
        return $this->threshold;
    }

    public function getWeight(): float
    {
        return $this->weight;
    }

    public function getUnits(): ?string
    {
        return $this->units;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getContext(): ?array
    {
        return $this->context;
    }

    /**
     * Serialize for JSON storage in evidence JSONB column.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'feature' => $this->feature->value,
            'observed' => $this->observed,
            'expected' => $this->expected,
            'threshold' => $this->threshold,
            'weight' => $this->weight,
            'units' => $this->units,
            'context' => $this->context,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            feature: Feature::from($data['feature']),
            observed: $data['observed'],
            expected: $data['expected'] ?? null,
            threshold: $data['threshold'] ?? null,
            weight: $data['weight'] ?? 1.0,
            units: $data['units'] ?? null,
            context: $data['context'] ?? null,
        );
    }
}
