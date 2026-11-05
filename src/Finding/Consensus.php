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
 * Quorum over a batch of findings from one observation.
 *
 * Detectors are independent processes, not independent witnesses: a single
 * temperature rise trips every level detector at once. Counting those as
 * several confirmations is how one event becomes a "high confidence" alert.
 * This counts distinct evidence axes instead, so corroboration still raises
 * confidence without inflating it.
 *
 * This is deliberately not a DetectorInterface implementation: it has to see
 * findings from other detectors, which process() cannot provide.
 */
final class Consensus
{
    /**
     * @param AnalyticalFinding[] $findings findings from one observation
     * @param FindingState $atLeast only findings at or beyond this state count
     * @return array{
     *     met: bool,
     *     axes: array<int, string>,
     *     clusters: array<int, string>,
     *     findings: int,
     *     independent: int
     * }
     */
    public static function evaluate(array $findings, FindingState $atLeast = FindingState::ACTIVE, int $requiredAxes = 2): array
    {
        $axes = [];
        $clusters = [];
        $count = 0;

        foreach ($findings as $finding) {
            if (self::rank($finding->getState()) < self::rank($atLeast)) {
                continue;
            }

            $axis = $finding->getContext()['evidence_axis']
                ?? EvidenceAxis::forFinding($finding->getFinding())?->value;
            if ($axis === null) {
                continue;
            }

            $count++;
            $axes[$axis] = true;
            $cluster = $finding->getContext()['evidence_group']
                ?? EvidenceAxis::clusterFor($finding->getFinding());
            if ($cluster !== null) {
                $clusters[$cluster] = true;
            }
        }

        $axes = array_keys($axes);
        $clusters = array_keys($clusters);

        return [
            'met' => count($axes) >= $requiredAxes,
            'axes' => $axes,
            'clusters' => $clusters,
            'findings' => $count,
            'independent' => count($axes),
        ];
    }

    /**
     * Strength ordering. Clearing and recovery states carry no positive
     * evidence, so they never satisfy a positive quorum however they rank.
     */
    private static function rank(FindingState $state): int
    {
        return match ($state) {
            FindingState::PENDING => 1,
            FindingState::ACTIVE => 2,
            FindingState::CONFIRMED => 3,
            default => 0,
        };
    }
}
