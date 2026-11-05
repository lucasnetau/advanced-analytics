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

use InvalidArgumentException;

/**
 * How long a finding must hold before it is promoted, confirmed or cleared.
 *
 * Two independent bases are supported, because they answer different questions:
 * evaluation counts describe detector confidence, wall-clock durations describe
 * how long the process has actually been misbehaving. A stream sampled every
 * 10s and one sampled every 10min should not need different thresholds to reach
 * "active" after the same physical duration.
 *
 * With no policy configured the historical evaluation-count behaviour applies,
 * so existing integrations are unaffected.
 */
final readonly class FindingPolicy
{
    public const int SCHEMA_VERSION = 1;

    public function __construct(
        public int $promoteAfterEvaluations = 3,
        public int $confirmAfterEvaluations = 10,
        public int $clearAfterEvaluations = 3,
        public ?float $promoteAfterSeconds = null,
        public ?float $confirmAfterSeconds = null,
        public ?float $clearAfterSeconds = null,
    ) {
        foreach (['promoteAfterEvaluations' => $promoteAfterEvaluations, 'confirmAfterEvaluations' => $confirmAfterEvaluations, 'clearAfterEvaluations' => $clearAfterEvaluations] as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException("{$name} must be at least 1");
            }
        }
        foreach (['promoteAfterSeconds' => $promoteAfterSeconds, 'confirmAfterSeconds' => $confirmAfterSeconds, 'clearAfterSeconds' => $clearAfterSeconds] as $name => $value) {
            if ($value !== null && $value <= 0.0) {
                throw new InvalidArgumentException("{$name} must be positive");
            }
        }
    }

    /**
     * Legacy behaviour: promotion and clearing counted in evaluations.
     */
    public static function sampleMode(): self
    {
        return new self();
    }

    /**
     * Wall-clock policy; evaluation counts still act as a floor so a single
     * burst of dense samples cannot promote on duration alone.
     */
    public static function timeMode(
        float $promoteAfterSeconds = 180.0,
        float $confirmAfterSeconds = 900.0,
        float $clearAfterSeconds = 180.0,
    ): self {
        return new self(
            promoteAfterEvaluations: 2,
            confirmAfterEvaluations: 3,
            clearAfterEvaluations: 2,
            promoteAfterSeconds: $promoteAfterSeconds,
            confirmAfterSeconds: $confirmAfterSeconds,
            clearAfterSeconds: $clearAfterSeconds,
        );
    }

    public function usesWallClock(): bool
    {
        return $this->promoteAfterSeconds !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA_VERSION,
            'promote_after_evaluations' => $this->promoteAfterEvaluations,
            'confirm_after_evaluations' => $this->confirmAfterEvaluations,
            'clear_after_evaluations' => $this->clearAfterEvaluations,
            'promote_after_seconds' => $this->promoteAfterSeconds,
            'confirm_after_seconds' => $this->confirmAfterSeconds,
            'clear_after_seconds' => $this->clearAfterSeconds,
        ];
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public static function fromArray(?array $data): ?self
    {
        if ($data === null) {
            return null;
        }
        return new self(
            promoteAfterEvaluations: (int)($data['promote_after_evaluations'] ?? 3),
            confirmAfterEvaluations: (int)($data['confirm_after_evaluations'] ?? 10),
            clearAfterEvaluations: (int)($data['clear_after_evaluations'] ?? 3),
            promoteAfterSeconds: isset($data['promote_after_seconds']) ? (float)$data['promote_after_seconds'] : null,
            confirmAfterSeconds: isset($data['confirm_after_seconds']) ? (float)$data['confirm_after_seconds'] : null,
            clearAfterSeconds: isset($data['clear_after_seconds']) ? (float)$data['clear_after_seconds'] : null,
        );
    }
}
