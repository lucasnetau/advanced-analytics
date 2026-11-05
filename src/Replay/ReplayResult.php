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

use Countable;
use IteratorAggregate;
use Traversable;

/**
 * Outcome of a replay: every lifecycle transition, in emission order.
 *
 * @implements IteratorAggregate<int, array<string, mixed>>
 */
final class ReplayResult implements Countable, IteratorAggregate
{
    /**
     * @param array<int, array<string, mixed>> $transitions
     * @param array<int, array<string, mixed>> $stateSnapshots optional per-row calculator+detector state
     * @param array<string, mixed>|null $finalState
     */
    public function __construct(
        private readonly string $sensorId,
        private readonly int $rows,
        private readonly array $transitions,
        private readonly array $stateSnapshots = [],
        private readonly ?array $finalState = null,
    ) {}

    public function getSensorId(): string
    {
        return $this->sensorId;
    }

    public function getRowCount(): int
    {
        return $this->rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTransitions(): array
    {
        return $this->transitions;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getStateSnapshots(): array
    {
        return $this->stateSnapshots;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFinalState(): ?array
    {
        return $this->finalState;
    }

    public function count(): int
    {
        return count($this->transitions);
    }

    public function getIterator(): Traversable
    {
        return new \ArrayIterator($this->transitions);
    }
}
