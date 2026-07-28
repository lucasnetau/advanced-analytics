<?php declare(strict_types=1);

/*
 * This file is part of the Advanced Analytics Package.
 *
 * (c) James Lucas <james@lucas.net.au>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */


namespace EdgeTelemetrics\AdvancedAnalytics\Tests;

use EdgeTelemetrics\AdvancedAnalytics\Stats;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StatsTest extends TestCase
{
    // ── Nelson Rule 1 ──────────────────────────────────────────────

    #[Test]
    public function nelsonRule1TriggersOnPointBeyond3Sigma(): void
    {
        $result = Stats::nelsonRule1([10.0, 10.0, 10.0, 10.0, 15.0], 10.0, 1.0);
        $this->assertNotNull($result);
        $this->assertGreaterThan(0.0, $result['strength']);
        $this->assertGreaterThanOrEqual(1, $result['severity']);
    }

    #[Test]
    public function nelsonRule1ReturnsNullWithin3Sigma(): void
    {
        $result = Stats::nelsonRule1([10.0, 10.1, 9.9, 10.05], 10.0, 1.0);
        $this->assertNull($result);
    }

    #[Test]
    public function nelsonRule1ReturnsNullOnZeroStdDev(): void
    {
        $result = Stats::nelsonRule1([10.0, 10.0], 10.0, 0.0);
        $this->assertNull($result);
    }

    #[Test]
    public function nelsonRule1Severity2OnExtremeDeviation(): void
    {
        $result = Stats::nelsonRule1([10.0, 10.0, 10.0, 10.0, 15.0], 10.0, 1.0);
        $this->assertNotNull($result);
        $this->assertSame(2, $result['severity']);
    }

    // ── Nelson Rule 2 ──────────────────────────────────────────────

    #[Test]
    public function nelsonRule2TriggersOn9ConsecutiveSameSide(): void
    {
        $values = [11.0, 11.0, 11.0, 11.0, 11.0, 11.0, 11.0, 11.0, 11.0];
        $result = Stats::nelsonRule2($values, 10.0);
        $this->assertNotNull($result);
        $this->assertSame(1, $result['severity']);
    }

    #[Test]
    public function nelsonRule2Severity2On12Consecutive(): void
    {
        $values = array_fill(0, 12, 11.0);
        $result = Stats::nelsonRule2($values, 10.0);
        $this->assertNotNull($result);
        $this->assertSame(2, $result['severity']);
    }

    #[Test]
    public function nelsonRule2ReturnsNullBelowMinimum(): void
    {
        $values = [11.0, 11.0, 11.0, 11.0, 11.0, 11.0, 11.0, 11.0]; // only 8
        $result = Stats::nelsonRule2($values, 10.0);
        $this->assertNull($result);
    }

    // ── Nelson Rule 3 ──────────────────────────────────────────────

    #[Test]
    public function nelsonRule3TriggersOnMonotonicTrend(): void
    {
        $readings = [
            ['raw' => 10.0, 'direction' => 1],
            ['raw' => 10.1, 'direction' => 1],
            ['raw' => 10.2, 'direction' => 1],
            ['raw' => 10.3, 'direction' => 1],
            ['raw' => 10.4, 'direction' => 1],
            ['raw' => 10.5, 'direction' => 1],
            ['raw' => 10.6, 'direction' => 1],
        ];
        $result = Stats::nelsonRule3($readings);
        $this->assertNotNull($result);
    }

    #[Test]
    public function nelsonRule3ReturnsNullWhenDirectionsMixed(): void
    {
        $readings = [
            ['raw' => 10.0, 'direction' => 1],
            ['raw' => 10.1, 'direction' => -1],
            ['raw' => 10.2, 'direction' => 1],
            ['raw' => 10.3, 'direction' => -1],
            ['raw' => 10.4, 'direction' => 1],
            ['raw' => 10.5, 'direction' => -1],
            ['raw' => 10.6, 'direction' => 1],
        ];
        $result = Stats::nelsonRule3($readings);
        $this->assertNull($result);
    }

    // ── Nelson Rule 4 ──────────────────────────────────────────────

    #[Test]
    public function nelsonRule4TriggersOnAlternating(): void
    {
        $values = [10.0, 11.0, 9.0, 12.0, 8.0, 13.0, 7.0, 14.0, 6.0, 15.0, 5.0, 16.0, 4.0, 17.0];
        $result = Stats::nelsonRule4($values);
        $this->assertNotNull($result);
    }

    #[Test]
    public function nelsonRule4ReturnsNullBelowMinimum(): void
    {
        $values = [10.0, 11.0, 9.0, 12.0, 8.0, 13.0]; // only 6
        $result = Stats::nelsonRule4($values);
        $this->assertNull($result);
    }

    // ── Nelson Rule 5 ──────────────────────────────────────────────

    #[Test]
    public function nelsonRule5TriggersOn2Beyond2Sigma(): void
    {
        $values = [10.0, 10.0, 10.0, 10.0, 10.0, 13.0, 13.5];
        $result = Stats::nelsonRule5($values, 10.0, 1.0);
        $this->assertNotNull($result);
    }

    #[Test]
    public function nelsonRule5ReturnsNullWithin2Sigma(): void
    {
        $values = [10.0, 10.5, 10.1, 10.3];
        $result = Stats::nelsonRule5($values, 10.0, 1.0);
        $this->assertNull($result);
    }

    // ── Nelson Rule 6 ──────────────────────────────────────────────

    #[Test]
    public function nelsonRule6TriggersOn4Beyond1Sigma(): void
    {
        $values = [10.0, 10.0, 11.5, 11.5, 11.5, 11.5];
        $result = Stats::nelsonRule6($values, 10.0, 1.0);
        $this->assertNotNull($result);
    }

    #[Test]
    public function nelsonRule6ReturnsNullBelowMinimum(): void
    {
        $values = [10.0, 11.5, 11.5, 11.5]; // only 3
        $result = Stats::nelsonRule6($values, 10.0, 1.0);
        $this->assertNull($result);
    }

    // ── Nelson Rule 7 ──────────────────────────────────────────────

    #[Test]
    public function nelsonRule7TriggersOnStratification(): void
    {
        $values = [10.0, 10.1, 9.9, 10.05, 9.95, 10.02, 9.98, 10.01, 9.99, 10.03, 9.97, 10.04, 9.96, 10.00, 9.98, 10.01];
        $result = Stats::nelsonRule7($values, 10.0, 1.0);
        $this->assertNotNull($result);
    }

    // ── Nelson Rule 8 ──────────────────────────────────────────────

    #[Test]
    public function nelsonRule8TriggersOnMixturePattern(): void
    {
        // Points alternating above/below mean, all beyond 1 sigma
        $values = [11.5, 8.5, 11.5, 8.5, 11.5, 8.5, 11.5, 8.5];
        $result = Stats::nelsonRule8($values, 10.0, 1.0);
        $this->assertNotNull($result);
    }

    #[Test]
    public function nelsonRule8ReturnsNullWhenWithinSigma(): void
    {
        $values = [10.0, 10.0, 10.0, 10.0, 10.0, 10.0, 10.0, 10.0];
        $result = Stats::nelsonRule8($values, 10.0, 1.0);
        $this->assertNull($result);
    }

    // ── Helper methods ─────────────────────────────────────────────

    #[Test]
    public function countConsecutiveSameSideCountsCorrectly(): void
    {
        $this->assertSame(3, Stats::countConsecutiveSameSide([9.0, 11.0, 11.0, 11.0], 10.0));
        $this->assertSame(1, Stats::countConsecutiveSameSide([11.0, 9.0], 10.0));
    }

    #[Test]
    public function countConsecutiveBeyondSigmaCountsCorrectly(): void
    {
        $this->assertSame(3, Stats::countConsecutiveBeyondSigma([10.0, 10.0, 12.0, 12.0, 12.0], 10.0, 1.0, 1.0));
        $this->assertSame(2, Stats::countConsecutiveBeyondSigma([10.0, 12.0, 12.5], 10.0, 1.0, 1.0));
    }

    #[Test]
    public function countAlternatingCountsCorrectly(): void
    {
        $this->assertSame(5, Stats::countAlternating([10.0, 11.0, 9.0, 12.0, 8.0]));
        $this->assertSame(1, Stats::countAlternating([10.0, 10.0]));
    }

    #[Test]
    public function countConsecutiveIdenticalCountsCorrectly(): void
    {
        $this->assertSame(3, Stats::countConsecutiveIdentical([10.0, 20.0, 20.0, 20.0]));
        $this->assertSame(1, Stats::countConsecutiveIdentical([10.0, 20.0]));
    }

    #[Test]
    public function rangeCalculatesCorrectly(): void
    {
        $this->assertSame(5.0, Stats::range([10.0, 15.0]));
        $this->assertSame(0.0, Stats::range([10.0, 10.0]));
    }

    #[Test]
    public function isStuckDetectsStuckSignal(): void
    {
        $this->assertTrue(Stats::isStuck([10.0, 10.001, 9.999, 10.0005]));
        $this->assertFalse(Stats::isStuck([10.0, 11.0, 9.0, 12.0]));
    }

    #[Test]
    public function directionPersistenceCalculatesCorrectly(): void
    {
        $this->assertSame(1.0, Stats::directionPersistence(1.0, [1, 1, 1]));
        $this->assertSame(0.0, Stats::directionPersistence(1.0, [-1, -1, -1]));
        $this->assertSame(0.5, Stats::directionPersistence(1.0, [1, -1, 1, -1]));
        $this->assertSame(0.0, Stats::directionPersistence(0.0, [1, 1]));
    }
}
