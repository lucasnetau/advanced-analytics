<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace EdgeTelemetrics\AdvancedAnalytics;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * One timestamped observation from a sensor.
 *
 * The canonical input to FeatureCalculator::computeMeasurement(). The legacy
 * FeatureCalculator::compute(float) path has no timestamp and therefore cannot
 * normalise rates, bound windows by duration, or detect gaps. observedAt should
 * carry an explicit timezone; toArray() always serialises one.
 */
final readonly class Measurement
{
    public const string QUALITY_COMPUTED = 'computed';
    public const string QUALITY_INTERPOLATED = 'interpolated';
    public const string QUALITY_STALE = 'stale';
    public const string QUALITY_MISSING = 'missing';

    /** @var array<int, string> */
    public const array QUALITIES = [
        self::QUALITY_COMPUTED,
        self::QUALITY_INTERPOLATED,
        self::QUALITY_STALE,
        self::QUALITY_MISSING,
    ];

    public function __construct(
        public string $sensorId,
        public DateTimeImmutable $observedAt,
        public float|int $value,
        public string $quality = self::QUALITY_COMPUTED,
        public ?int $sequence = null,
    ) {
        if (!in_array($quality, self::QUALITIES, true)) {
            throw new InvalidArgumentException(
                "Unsupported measurement quality '{$quality}'; expected one of " . implode(', ', self::QUALITIES),
            );
        }
        if (is_float($value) && !is_finite($value)) {
            throw new InvalidArgumentException('Measurement value must be finite');
        }
    }

    public function isUsableForBaseline(): bool
    {
        return $this->quality === self::QUALITY_COMPUTED;
    }

    public function epochSeconds(): float
    {
        return (float)$this->observedAt->format('U.u');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sensor_id' => $this->sensorId,
            'observed_at' => $this->observedAt->format(DateTimeInterface::ATOM),
            'value' => $this->value,
            'quality' => $this->quality,
            'sequence' => $this->sequence,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            sensorId: (string)($data['sensor_id'] ?? ''),
            observedAt: new DateTimeImmutable((string)($data['observed_at'] ?? '')),
            value: (float)($data['value'] ?? 0),
            quality: (string)($data['quality'] ?? self::QUALITY_COMPUTED),
            sequence: isset($data['sequence']) ? (int)$data['sequence'] : null,
        );
    }

    public static function utc(string $datetime): DateTimeImmutable
    {
        return new DateTimeImmutable($datetime, new DateTimeZone('UTC'));
    }
}
