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

use EdgeTelemetrics\AdvancedAnalytics\Detector\TimeOutsideBandDetector;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use PHPUnit\Framework\TestCase;

class TimeOutsideBandDetectorTest extends TestCase
{
    private const string START = '2026-09-23 10:00:00';

    private function vector(float $value, int $offsetSeconds = 0): FeatureVector
    {
        return new FeatureVector([
            'raw' => $value,
            'sensor_id' => 'test',
            'datetime' => self::at($offsetSeconds),
        ]);
    }

    private static function at(int $offsetSeconds): string
    {
        return (new \DateTimeImmutable(self::START))
            ->modify(sprintf('%+d seconds', $offsetSeconds))
            ->format('Y-m-d H:i:s');
    }

    /**
     * @param array<int, \EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding> $findings
     * @return array<int, \EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding>
     */
    private function band(array $findings): array
    {
        return array_values(array_filter($findings, fn($f) => $f->getFinding() === 'band_exceeded'));
    }

    /**
     * @return array<int, \EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding>
     */
    private function feed(TimeOutsideBandDetector $detector, float $value, int $from, int $to, int $step = 60): array
    {
        $all = [];
        for ($offset = $from; $offset <= $to; $offset += $step) {
            $all = array_merge($all, $detector->process($this->vector($value, $offset)));
        }
        return $all;
    }

    public function testSecondExcursionDoesNotInheritEarlierDuration(): void
    {
        $detector = new TimeOutsideBandDetector(2.0, 8.0, 300.0, 1800.0);

        $detector->process($this->vector(1.0, 0));
        $detector->process($this->vector(1.0, 3600));
        $detector->process($this->vector(9.0, 3601));

        self::assertSame(self::at(3601), $detector->getState()['upperStart'], 'A fresh upper excursion starts its own timer');

        $detector->process($this->vector(9.5, 6602));
        $findings = $this->feed($detector, 9.5, 9602, 12602);

        $band = $this->band($findings);
        self::assertNotEmpty($band);
        $context = $band[0]->getEvidence()[0]->getContext();
        self::assertSame('upper', $context['side']);
        self::assertSame(6541.0, $context['duration_s'], 'Duration is scoped to the current episode');
    }

    public function testFreshUpperCrossingCannotInheritCriticalSeverityFromPriorLowerExcursion(): void
    {
        $detector = new TimeOutsideBandDetector(2.0, 8.0, 300.0, 1800.0);

        $lower = $this->feed($detector, 1.0, 0, 2400);
        self::assertNotEmpty($this->band($lower));

        $inBand = $this->feed($detector, 5.0, 2460, 2760);
        self::assertNotEmpty(
            array_filter($inBand, fn($f) => $f->getState() === FindingState::CLEARED),
            'Long lower excursion must clear once back in band',
        );

        $fresh = $this->band($detector->process($this->vector(8.09, 2820)));
        self::assertNotEmpty($fresh, 'A fresh upper crossing starts a new episode');
        self::assertSame(0, $fresh[0]->getSeverity());
        self::assertSame(0.0, $fresh[0]->getEvidence()[0]->getContext()['duration_s']);
    }

    public function testUpperAndLowerEpisodesAreTrackedIndependently(): void
    {
        $detector = new TimeOutsideBandDetector(2.0, 8.0, 300.0, 1800.0);

        $detector->process($this->vector(1.0, 0));
        $detector->process($this->vector(1.0, 60));
        $state = $detector->getState();
        self::assertNotNull($state['lowerStart']);
        self::assertNull($state['upperStart']);

        $detector->process($this->vector(5.0, 61));
        self::assertNull($detector->getState()['lowerStart'], 'Re-entry clears the lower episode');
    }

    public function testOneSidedBandIgnoresOppositeSide(): void
    {
        $detector = new TimeOutsideBandDetector(null, 8.0, 300.0, 1800.0);

        for ($i = 0; $i < 10; $i++) {
            $detector->process($this->vector(-40.0, $i * 60));
        }
        self::assertNull($detector->getState()['lowerStart']);
        self::assertNull($detector->getState()['upperStart']);

        $detector->process($this->vector(9.0, 600));
        self::assertNotNull($detector->getState()['upperStart']);
    }

    public function testReEntryClearsWithCause(): void
    {
        $detector = new TimeOutsideBandDetector(2.0, 8.0, 300.0, 1800.0);

        $this->feed($detector, 9.0, 0, 180);
        $findings = $this->feed($detector, 5.0, 240, 540);

        $cleared = array_values(array_filter($findings, fn($f) => $f->getState() === FindingState::CLEARED));
        self::assertNotEmpty($cleared, 'Returning to band must clear the finding');
        self::assertSame('recovery_complete', $cleared[0]->getContext()['cause']);
        self::assertArrayHasKey('previous_state', $cleared[0]->getContext());
    }

    public function testStateRoundTripPreservesOpenEpisode(): void
    {
        $detector = new TimeOutsideBandDetector(2.0, 8.0);
        $detector->process($this->vector(9.0, 0));
        $detector->process($this->vector(9.5, 60));

        $restored = new TimeOutsideBandDetector(2.0, 8.0);
        $restored->restoreState($detector->getState());

        self::assertSame($detector->getState()['upperStart'], $restored->getState()['upperStart']);

        $a = $detector->process($this->vector(9.9, 4000));
        $b = $restored->process($this->vector(9.9, 4000));
        self::assertSame(array_map(fn($f) => $f->toArray(), $a), array_map(fn($f) => $f->toArray(), $b));
    }

    public function testLegacyStateKeyIsAdoptedByNextObservedSide(): void
    {
        $detector = new TimeOutsideBandDetector(2.0, 8.0);
        $detector->restoreState(['exceedStart' => '2026-09-23 10:00:00', 'exceedValue' => 1.0]);

        $detector->process($this->vector(9.0, 600));
        self::assertSame(self::at(0), $detector->getState()['upperStart']);
    }

    public function testEvaluateDoesNotAdvanceLifecycleState(): void
    {
        $detector = new TimeOutsideBandDetector(2.0, 8.0);
        $vector = $this->vector(9.0, 0);

        $first = $detector->evaluate($vector);
        $second = $detector->evaluate($vector);

        self::assertCount(1, $first);
        self::assertSame(
            array_map(fn($f) => $f->toArray(), $first),
            array_map(fn($f) => $f->toArray(), $second),
        );
        self::assertArrayNotHasKey(
            'findingStates',
            $detector->getState()['findingState'],
            'evaluate() must not touch the lifecycle',
        );
    }
}
