<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace EdgeTelemetrics\AdvancedAnalytics\Replay;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Describes a replay fixture: which file, which sensor, and any known labels.
 */
final readonly class ReplayManifest
{
    /**
     * @param array<int, array{start: string, end: string}> $normalWindows
     */
    public function __construct(
        public string $sensorId,
        public string $failureAt,
        public array $normalWindows,
        public string $fixture,
        public string $timeColumn = 'sample_time',
        public ?string $valueColumn = null,
        public string $timezone = 'UTC',
        public bool $labelsProvisional = false,
        public string $basePath = '',
    ) {}

    public static function fromFile(string $path): self
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Replay manifest not readable: {$path}");
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("Replay manifest is not valid JSON: {$path}");
        }

        return self::fromArray($data, dirname($path));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, string $basePath = ''): self
    {
        $windows = [];
        foreach ($data['normal_windows'] ?? [] as $window) {
            $windows[] = ['start' => (string)$window['start'], 'end' => (string)$window['end']];
        }

        return new self(
            sensorId: (string)($data['sensor_id'] ?? ''),
            failureAt: (string)($data['failure_at'] ?? ''),
            normalWindows: $windows,
            fixture: (string)($data['fixture'] ?? ''),
            timeColumn: (string)($data['time_column'] ?? 'sample_time'),
            valueColumn: isset($data['value_column']) ? (string)$data['value_column'] : null,
            timezone: (string)($data['timezone'] ?? 'UTC'),
            labelsProvisional: (bool)($data['labels_provisional'] ?? false),
            basePath: $basePath,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'sensor_id' => $this->sensorId,
            'failure_at' => $this->failureAt,
            'normal_windows' => $this->normalWindows,
            'fixture' => $this->fixture,
            'time_column' => $this->timeColumn,
            'value_column' => $this->valueColumn,
            'timezone' => $this->timezone,
            'labels_provisional' => $this->labelsProvisional,
        ];
    }

    public function fixturePath(): string
    {
        if ($this->fixture === '' || str_starts_with($this->fixture, '/')) {
            return $this->fixture;
        }
        return ($this->basePath !== '' ? $this->basePath . DIRECTORY_SEPARATOR : '') . $this->fixture;
    }

    public function timezoneObj(): DateTimeZone
    {
        return new DateTimeZone($this->timezone);
    }

    public function failureTime(): ?DateTimeImmutable
    {
        return $this->failureAt === '' ? null : self::parse($this->failureAt, $this->timezoneObj());
    }

    public function isNormalWindow(DateTimeImmutable $when): bool
    {
        foreach ($this->normalWindows as $window) {
            $start = self::parse($window['start'], $this->timezoneObj());
            $end = self::parse($window['end'], $this->timezoneObj());
            if ($when >= $start && $when <= $end) {
                return true;
            }
        }
        return false;
    }

    public static function parse(string $datetime, DateTimeZone $timezone): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $datetime, $timezone);
        if ($parsed !== false) {
            return $parsed;
        }
        if (($parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $datetime, $timezone)) !== false) {
            return $parsed;
        }

        try {
            return new DateTimeImmutable($datetime, $timezone);
        } catch (\Exception $e) {
            throw new RuntimeException("Unparseable timestamp: {$datetime}", 0, $e);
        }
    }
}
