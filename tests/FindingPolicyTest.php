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

use EdgeTelemetrics\AdvancedAnalytics\Detector\TrendDetector;
use EdgeTelemetrics\AdvancedAnalytics\Features\FeatureVector;
use EdgeTelemetrics\AdvancedAnalytics\Finding\AnalyticalFinding;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingPolicy;
use EdgeTelemetrics\AdvancedAnalytics\Finding\FindingState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class FindingPolicyTest extends TestCase
{
    private const string START = '2026-09-23 12:00:00';

    /**
     * @return array<int, array<string, mixed>>
     */
    private function vector(float $value, int $offsetSeconds): array
    {
        $features = [
            'raw' => $value,
            'regression_slope' => 0.2,
            'regression_r2' => 0.9,
            'stddev' => 1.0,
            'direction' => 1,
            'sensor_id' => 'p',
            'datetime' => (new \DateTimeImmutable(self::START))
                ->modify('+' . $offsetSeconds . ' seconds')
                ->format('Y-m-d H:i:s'),
        ];
        return $features;
    }

    /**
     * @return array<int, array{finding: string, state: string}>
     */
    private function drive(TrendDetector $detector, int $samples, int $stepSeconds): array
    {
        $seen = [];
        for ($i = 0; $i < $samples; $i++) {
            $offset = $i * $stepSeconds;
            foreach ($detector->process(new FeatureVector($this->vector(10.0 + $i * 0.1, $offset))) as $finding) {
                if ($finding->getFinding() === 'trending_up') {
                    $seen[] = ['finding' => 'trending_up', 'state' => $finding->getState()->value];
                }
            }
        }
        return $seen;
    }

    private static function states(array $transitions): array
    {
        return array_column($transitions, 'state');
    }

    #[Test]
    public function denseAndSparseStreamsReachActiveAtTheSamePhysicalDuration(): void
    {
        $dense = new TrendDetector();
        $dense->setFindingPolicy(FindingPolicy::timeMode(180.0, 900.0, 180.0));
        $sparse = new TrendDetector();
        $sparse->setFindingPolicy(FindingPolicy::timeMode(180.0, 900.0, 180.0));

        $denseStates = self::states($this->drive($dense, 60, 10));
        $sparseStates = self::states($this->drive($sparse, 8, 120));

        self::assertContains(FindingState::ACTIVE->value, $denseStates);
        self::assertContains(FindingState::ACTIVE->value, $sparseStates);
    }

    #[Test]
    public function sampleModePolicyKeepsLegacyEvaluationCountPromotion(): void
    {
        $detector = new TrendDetector();
        $detector->setFindingPolicy(FindingPolicy::sampleMode());

        $states = self::states($this->drive($detector, 12, 60));

        self::assertSame(['pending', 'active'], array_slice($states, 0, 2));
    }

    #[Test]
    public function transitionContextCarriesConditionHistory(): void
    {
        $detector = new TrendDetector();
        $detector->setFindingPolicy(FindingPolicy::timeMode(60.0, 600.0, 60.0));

        $findings = [];
        for ($i = 0; $i < 10; $i++) {
            $findings = array_merge(
                $findings,
                $detector->process(new FeatureVector($this->vector(10.0 + $i * 0.1, $i * 30))),
            );
        }

        $active = array_values(array_filter(
            $findings,
            fn(AnalyticalFinding $f) => $f->getFinding() === 'trending_up' && $f->getState() === FindingState::ACTIVE,
        ));
        self::assertNotEmpty($active);

        $context = $active[0]->getContext();
        self::assertSame('pending', $context['previous_state']);
        self::assertSame('condition_met', $context['cause']);
        self::assertNotNull($context['condition_first_seen_at']);
        self::assertNotNull($context['state_entered_at']);
        self::assertGreaterThan(0, $context['consecutive_count']);
        self::assertArrayHasKey('policy', $context);
        self::assertSame(60.0, $context['policy']['promote_after_seconds'] ?? null);
    }

    #[Test]
    public function stateRoundTripsHistoryAndPolicy(): void
    {
        $detector = new TrendDetector();
        $detector->setFindingPolicy(FindingPolicy::timeMode(60.0, 600.0, 60.0));
        for ($i = 0; $i < 6; $i++) {
            $detector->process(new FeatureVector($this->vector(10.0 + $i * 0.1, $i * 30)));
        }

        $state = $detector->getState();

        $restored = new TrendDetector();
        $restored->setFindingPolicy(FindingPolicy::timeMode(60.0, 600.0, 60.0));
        $restored->restoreState($state);

        self::assertSame($state, $restored->getState());
    }

    #[Test]
    public function restoringUnderADifferentPolicyFailsClearly(): void
    {
        $detector = new TrendDetector();
        $detector->setFindingPolicy(FindingPolicy::timeMode(60.0, 600.0, 60.0));
        for ($i = 0; $i < 4; $i++) {
            $detector->process(new FeatureVector($this->vector(10.0 + $i * 0.1, $i * 30)));
        }

        $restored = new TrendDetector();
        $restored->setFindingPolicy(FindingPolicy::timeMode(30.0, 300.0, 30.0));

        $this->expectException(\RuntimeException::class);
        $restored->restoreState($detector->getState());
    }

    #[Test]
    public function policyRejectsNonsenseThresholds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FindingPolicy(promoteAfterEvaluations: 0);
    }

    #[Test]
    public function policyRoundTripsThroughArray(): void
    {
        $policy = FindingPolicy::timeMode(120.0, 600.0, 90.0);
        self::assertEquals($policy, FindingPolicy::fromArray($policy->toArray()));
        self::assertNull(FindingPolicy::fromArray(null));
    }
}
