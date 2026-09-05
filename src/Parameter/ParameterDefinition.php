<?php declare(strict_types=1);

namespace EdgeTelemetrics\AdvancedAnalytics\Parameter;

use EdgeTelemetrics\AdvancedAnalytics\Parameter\DataSource;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ParameterType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\SamplingType;
use EdgeTelemetrics\AdvancedAnalytics\Parameter\ValueDomain;

/**
 * Describes the characteristics of a sensor's data for detector matching.
 *
 * Used by detectors to determine if they are applicable to a given sensor.
 * Loaded into Collective Memory at engine startup and updated on sensor/source changes.
 */
readonly class ParameterDefinition
{
    public function __construct(
        public ParameterType $type,
        public DataSource $dataSource,
        public SamplingType $samplingType,
        public ValueDomain $valueDomain,
        public ?int $samplingInterval = null,
        public ?string $units = null,
    ) {}

    /**
     * Build from an array (e.g. from Memory or JSON).
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            type: ParameterType::from($data['type']),
            dataSource: DataSource::from($data['dataSource']),
            samplingType: SamplingType::from($data['samplingType']),
            valueDomain: ValueDomain::from($data['valueDomain']),
            samplingInterval: $data['samplingInterval'] ?? null,
            units: $data['units'] ?? null,
        );
    }

    /**
     * Serialise to array for Memory storage.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'dataSource' => $this->dataSource->value,
            'samplingType' => $this->samplingType->value,
            'valueDomain' => $this->valueDomain->value,
            'samplingInterval' => $this->samplingInterval,
            'units' => $this->units,
        ];
    }
}
