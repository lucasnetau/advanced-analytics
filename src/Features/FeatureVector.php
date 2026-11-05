<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Features;

/**
 * Immutable value object wrapping a set of computed features for a single measurement.
 * Detectors receive this and access values through the Feature enum.
 */
class FeatureVector
{
    /** @var array<string, FeatureValue> */
    private array $features;

    private string $sensorId;
    private string $datetime;

    /**
     * @param array<string, mixed> $data Flat feature array from the features event
     */
    public function __construct(array $data)
    {
        $this->sensorId = (string)($data['sensor_id'] ?? '');
        $this->datetime = $data['datetime'] ?? '';

        $this->features = [];
        foreach (Feature::cases() as $feature) {
            $value = $data[$feature->value] ?? null;
            if ($value instanceof FeatureValue) {
                $this->features[$feature->value] = $value;
            } else {
                $this->features[$feature->value] = FeatureValue::fromRaw(
                    $value,
                    'streaming',
                    $this->datetime,
                );
            }
        }
    }

    public function getSensorId(): string
    {
        return $this->sensorId;
    }

    public function getDatetime(): string
    {
        return $this->datetime;
    }

    /**
     * Get a feature value by enum case.
     */
    public function get(Feature $feature): FeatureValue
    {
        return $this->features[$feature->value] ?? FeatureValue::missing();
    }

    /**
     * Get the raw numeric value of a feature, or null if missing.
     */
    public function getValue(Feature $feature): float|int|null
    {
        return $this->get($feature)->getValue();
    }

    /**
     * Get a feature value's numeric value, throwing if missing.
     */
    public function require(Feature $feature): float|int
    {
        $value = $this->get($feature)->getValue();
        if ($value === null) {
            throw new \RuntimeException("Required feature '{$feature->value}' is not set");
        }
        return $value;
    }

    /**
     * Check if a feature is available (present and non-missing).
     */
    public function has(Feature $feature): bool
    {
        return $this->get($feature)->isAvailable();
    }

    /**
     * Check if all required features are available.
     *
     * @param Feature[] $required
     */
    public function hasAll(array $required): bool
    {
        foreach ($required as $feature) {
            if (!$this->has($feature)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Convert to flat array for serialization (e.g. Redis event).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'sensor_id' => $this->sensorId,
            'datetime' => $this->datetime,
        ];
        foreach ($this->features as $key => $fv) {
            $data[$key] = $fv->getValue();
        }
        return $data;
    }

    /**
     * Convert to array with full metadata (for evidence storage).
     *
     * @return array<string, mixed>
     */
    public function toMetadataArray(): array
    {
        $data = [
            'sensor_id' => $this->sensorId,
            'datetime' => $this->datetime,
        ];
        foreach ($this->features as $key => $fv) {
            $data[$key] = $fv->toArray();
        }
        return $data;
    }
}
