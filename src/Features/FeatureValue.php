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
 * Wraps a feature value with provenance metadata.
 * Knows what computed it, whether it's trustworthy, and when it was produced.
 */
class FeatureValue
{
    public const string QUALITY_COMPUTED = 'computed';
    public const string QUALITY_INTERPOLATED = 'interpolated';
    public const string QUALITY_MISSING = 'missing';
    public const string QUALITY_STALE = 'stale';

    public function __construct(
        private readonly float|int|null $value,
        private readonly string $quality = self::QUALITY_COMPUTED,
        private readonly string $source = 'streaming',
        private readonly string $timestamp = '',
    ) {}

    public function getValue(): float|int|null
    {
        return $this->value;
    }

    public function getQuality(): string
    {
        return $this->quality;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getTimestamp(): string
    {
        return $this->timestamp;
    }

    public function isAvailable(): bool
    {
        return $this->quality !== self::QUALITY_MISSING && $this->value !== null;
    }

    /**
     * Create a missing feature placeholder.
     */
    public static function missing(string $source = 'streaming'): self
    {
        return new self(null, self::QUALITY_MISSING, $source);
    }

    /**
     * Create from a raw value (e.g. from a Redis event).
     */
    public static function fromRaw(float|int|null $value, string $source = 'streaming', string $timestamp = ''): self
    {
        return new self($value, $value !== null ? self::QUALITY_COMPUTED : self::QUALITY_MISSING, $source, $timestamp);
    }

    /**
     * Serialize to array for JSON evidence storage.
     *
     * @return array{value: mixed, quality: string, source: string, timestamp: string}
     */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'quality' => $this->quality,
            'source' => $this->source,
            'timestamp' => $this->timestamp,
        ];
    }
}
