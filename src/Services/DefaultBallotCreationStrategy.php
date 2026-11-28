<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Services;

use Polis\Plugin\Voting\Contracts\BallotCreationStrategy;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Support\VotableItem;

/**
 * The package's default ballot creation strategy — the selection logic extracted
 * verbatim from the engine so today's behavior is preserved exactly.
 *
 * It offers the next head-to-head pair using the smart weighting in
 * {@see ScoreProximityWeighting} (score proximity + low-comparison boost + pair
 * freshness), honours a session's focus item, drives the "find the best"
 * king-of-the-hill tournament, and respects the session's `allow_same_list`
 * option (defaulting to ALLOW same-list pairs when the session leaves it unset).
 *
 * A consumer binds its own {@see BallotCreationStrategy} to change the candidate
 * pool, eligibility or arity; the engine persists whatever set this returns.
 */
class DefaultBallotCreationStrategy implements BallotCreationStrategy
{
    public function nextBallot(VotingSession $session): ?array
    {
        if (! $session->isActive()) {
            return null;
        }

        $pool = $this->pool($session);
        if (count($pool) < 2) {
            return null;
        }

        if ($session->is_find_the_best) {
            return $this->nextFindTheBestPair($session, $pool);
        }

        $allowSameList = $this->allowsSameListComparisons($session);
        $compared = $this->comparedHandles($session);

        // Build the candidate list respecting the focus item (if any) and the
        // session's same-list rule.
        $focus = $this->focusItem($session, $pool);

        if ($focus !== null) {
            $opponent = $this->selectOpponent($session, $focus, $pool, $compared, $allowSameList);

            return $opponent !== null ? [$focus, $opponent] : null;
        }

        // No fixed focus: pick the first uncompared eligible pair by weighting.
        return $this->selectAnyPair($session, $pool, $compared, $allowSameList);
    }

    /**
     * Whether two items from the SAME list may be paired. A session opts out
     * (e.g. a cross-list prioritization) via `allow_same_list = false`; absent
     * that, same-list pairs are allowed.
     */
    private function allowsSameListComparisons(VotingSession $session): bool
    {
        return $session->allow_same_list ?? true;
    }

    /**
     * @param  array<int, VotableItem>  $pool
     * @param  array<string, true>  $compared
     * @return array{0: VotableItem, 1: VotableItem}|null
     */
    private function selectAnyPair(VotingSession $session, array $pool, array $compared, bool $allowSameList): ?array
    {
        $scores = $this->scoresByHandle($session);

        foreach ($pool as $focus) {
            $opponent = $this->selectOpponent($session, $focus, $pool, $compared, $allowSameList, $scores);
            if ($opponent !== null) {
                return [$focus, $opponent];
            }
        }

        return null;
    }

    /**
     * Pick the best opponent for a focus item: eligible, uncompared, weighted by
     * score proximity + low-comparison boost + pair freshness.
     *
     * @param  array<int, VotableItem>  $pool
     * @param  array<string, true>  $compared
     * @param  array<string, float>|null  $scores
     */
    private function selectOpponent(
        VotingSession $session,
        VotableItem $focus,
        array $pool,
        array $compared,
        bool $allowSameList,
        ?array $scores = null
    ): ?VotableItem {
        $scores ??= $this->scoresByHandle($session);
        $counts = $this->comparisonCountsByHandle($session);

        $focusScore = $scores[$focus->handle()] ?? 0.0;
        $minComparisons = $counts === [] ? 0 : (int) min($counts);
        $maxComparisons = $counts === [] ? 0 : (int) max($counts);

        $weights = [];
        $candidates = [];

        foreach ($pool as $candidate) {
            if ($candidate->equals($focus)) {
                continue;
            }
            // Same-list pairs are forbidden when the session opts out.
            if (! $allowSameList
                && $candidate->listId !== null
                && $focus->listId !== null
                && $candidate->listId === $focus->listId) {
                continue;
            }
            $pairKey = $this->pairKey($focus, $candidate);
            if (isset($compared[$pairKey])) {
                continue;
            }

            $candidateScore = $scores[$candidate->handle()] ?? 0.0;
            $candidateComparisons = $counts[$candidate->handle()] ?? 0;

            $weight = ScoreProximityWeighting::proximityWeight($focusScore, $candidateScore)
                * ScoreProximityWeighting::lowComparisonBoost($candidateComparisons, $minComparisons, $maxComparisons)
                * ScoreProximityWeighting::pairFreshnessWeight(
                    ($counts[$focus->handle()] ?? 0) + $candidateComparisons
                );

            $idx = count($candidates);
            $candidates[$idx] = $candidate;
            $weights[$idx] = $weight;
        }

        if ($candidates === []) {
            return null;
        }

        $total = array_sum($weights);
        // Deterministic midpoint draw keeps selection reproducible/testable while
        // still honouring the weights (highest-weighted bucket wins the midpoint).
        $pick = ScoreProximityWeighting::pickByCumulativeWeight($weights, $total / 2);

        return $pick === null ? null : $candidates[$pick];
    }

    /**
     * @param  array<int, VotableItem>  $pool
     * @return array{0: VotableItem, 1: VotableItem}|null
     */
    private function nextFindTheBestPair(VotingSession $session, array $pool): ?array
    {
        if ($session->champion_votable_id === null) {
            return null;
        }
        $champion = new VotableItem((string) $session->champion_votable_type, (int) $session->champion_votable_id);

        $compared = $this->comparedHandles($session);
        foreach ($pool as $candidate) {
            if ($candidate->equals($champion)) {
                continue;
            }
            if (! isset($compared[$this->pairKey($champion, $candidate)])) {
                return [$champion, $candidate];
            }
        }

        return null;
    }

    // -----------------------------------------------------------------
    // State reads
    // -----------------------------------------------------------------

    /**
     * @return array<int, VotableItem>
     */
    private function pool(VotingSession $session): array
    {
        $pool = $session->group_placements['pool'] ?? [];

        return array_map(static fn (array $i): VotableItem => VotableItem::fromArray($i), $pool);
    }

    /**
     * @param  array<int, VotableItem>  $pool
     */
    private function focusItem(VotingSession $session, array $pool): ?VotableItem
    {
        if ($session->focus_votable_id === null) {
            return null;
        }
        $focus = new VotableItem((string) $session->focus_votable_type, (int) $session->focus_votable_id);
        foreach ($pool as $item) {
            if ($item->equals($focus)) {
                return $item;
            }
        }

        return $focus;
    }

    /**
     * The set of already-decided/skipped ballot keys in this session, keyed by
     * `pair_key`. Soft-deleted (undone) ballots are excluded, so an undone set is
     * free to be offered again.
     *
     * @return array<string, true>
     */
    private function comparedHandles(VotingSession $session): array
    {
        $rows = Ballot::query()->where('voting_session_id', $session->id)->get(['pair_key']);
        $compared = [];
        foreach ($rows as $row) {
            if ($row->pair_key !== null) {
                $compared[$row->pair_key] = true;
            }
        }

        return $compared;
    }

    /**
     * @return array<string, float>
     */
    private function scoresByHandle(VotingSession $session): array
    {
        $rows = ItemRanking::query()
            ->where('owner_type', $session->owner_type)
            ->where('owner_id', $session->owner_id)
            ->where('voting_type', $session->voting_type)
            ->get(['votable_type', 'votable_id', 'aggregate_score']);

        $scores = [];
        foreach ($rows as $row) {
            $scores[$row->votable_type.'#'.$row->votable_id] = (float) $row->aggregate_score;
        }

        return $scores;
    }

    /**
     * @return array<string, int>
     */
    private function comparisonCountsByHandle(VotingSession $session): array
    {
        $rows = ItemRanking::query()
            ->where('owner_type', $session->owner_type)
            ->where('owner_id', $session->owner_id)
            ->where('voting_type', $session->voting_type)
            ->get(['votable_type', 'votable_id', 'total_comparisons']);

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row->votable_type.'#'.$row->votable_id] = (int) $row->total_comparisons;
        }

        return $counts;
    }

    /**
     * Order-independent pair_key across the SET of polymorphic votables.
     */
    private function pairKey(VotableItem ...$items): string
    {
        return ComparisonPairKey::forVotables(...$items);
    }
}
