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
 * Finite state machine for analytical findings.
 *
 * Unknown → Pending → Active → Confirmed → Recovering → Cleared → Archived
 *
 * Unknown: initial state, no evaluation yet
 * Pending: detector has fired, awaiting confirmation (e.g. consecutive evaluations)
 * Active:  finding is confirmed active
 * Confirmed: sustained active state (long-lived fault)
 * Recovering: condition is easing but not yet cleared
 * Cleared: condition no longer met
 * Archived: historical record, no longer tracked
 */
enum FindingState: string
{
    case UNKNOWN = 'unknown';
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case CONFIRMED = 'confirmed';
    case RECOVERING = 'recovering';
    case CLEARED = 'cleared';
    case ARCHIVED = 'archived';

    /**
     * Valid transitions from this state.
     *
     * @return self[]
     */
    public function transitions(): array
    {
        return match ($this) {
            self::UNKNOWN    => [self::PENDING],
            self::PENDING    => [self::ACTIVE, self::CLEARED],
            self::ACTIVE     => [self::CONFIRMED, self::RECOVERING, self::CLEARED],
            self::CONFIRMED  => [self::RECOVERING, self::CLEARED],
            self::RECOVERING => [self::ACTIVE, self::CLEARED],
            self::CLEARED    => [self::PENDING, self::ARCHIVED],
            self::ARCHIVED   => [self::PENDING],
        };
    }

    /**
     * Check if a transition to $target is valid.
     */
    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->transitions(), true);
    }

    /**
     * Determine the next state given whether the detector is still firing.
     *
     * @param bool $conditionActive  whether the detector condition is currently met
     * @param int  $evaluationCount  how many consecutive evaluations in current state
     */
    public function next(bool $conditionActive, int $evaluationCount = 1): self
    {
        return match ($this) {
            self::UNKNOWN => $conditionActive ? self::PENDING : self::UNKNOWN,

            self::PENDING => $conditionActive
                ? ($evaluationCount >= 3 ? self::ACTIVE : self::PENDING)
                : self::CLEARED,

            self::ACTIVE => $conditionActive
                ? ($evaluationCount >= 10 ? self::CONFIRMED : self::ACTIVE)
                : self::RECOVERING,

            self::CONFIRMED => $conditionActive
                ? self::CONFIRMED
                : self::RECOVERING,

            self::RECOVERING => $conditionActive
                ? self::ACTIVE
                : ($evaluationCount >= 3 ? self::CLEARED : self::RECOVERING),

            self::CLEARED => $conditionActive ? self::PENDING : self::CLEARED,

            self::ARCHIVED => $conditionActive ? self::PENDING : self::ARCHIVED,
        };
    }
}
