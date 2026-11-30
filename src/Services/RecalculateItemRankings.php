<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Services;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Polis\Plugin\Voting\Contracts\RankingRecalculator;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Models\BallotItem;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * Rebuilds {@see ItemRanking} tallies for an owner + ledger (`list_id`) FROM the
 * active ballot ledger, then reassigns the dense strict ordinals.
 *
 * It re-derives EVERY row's `wins` / `total_comparisons` / `aggregate_score`
 * purely from the ballots that currently count:
 *
 *   - total_comparisons = the votable's ballot_items in DECIDED ballots;
 *   - wins              = those ballot_items whose score > 0;
 *   - aggregate_score   = wins / total (0 when the votable has no live ballots).
 *
 * Soft-deleted ballots are excluded by the {@see SoftDeletes}
 * global scope on {@see Ballot} — never filtered by hand here — so the result
 * reflects exactly the ballots a consumer has left active. A votable whose every
 * ballot was soft-deleted (it left a list) drops to a zero row; restoring those
 * ballots and recomputing brings its score back. Dense `global_rank` ordinals are
 * then assigned over the scope by one ordered pass.
 */
final class RecalculateItemRankings implements RankingRecalculator
{
    public function recalculate(string $ownerType, int $ownerId, int $listId): void
    {
        $aggregates = $this->aggregateActiveBallots($ownerType, $ownerId, $listId);

        // Re-derive every ranking row in the scope from the active aggregates. A
        // row absent from the aggregates has no surviving ballot, so it zeroes out.
        ItemRanking::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('list_id', $listId)
            ->get()
            ->each(function (ItemRanking $row) use ($aggregates): void {
                $key = $row->votable_type.'#'.$row->votable_id;
                $wins = $aggregates[$key]['wins'] ?? 0;
                $total = $aggregates[$key]['total'] ?? 0;

                $row->wins = $wins;
                $row->total_comparisons = $total;
                $row->aggregate_score = AggregateScoreCalculator::score($wins, $total);
                $row->save();
            });

        // Reassign dense strict ordinals (global_rank) over the scope.
        $this->assignRanks($ownerType, $ownerId, $listId);
    }

    /**
     * Recompute a dense strict 1..N `global_rank` over the (owner, list_id) scope,
     * ordered by aggregate_score DESC, total_comparisons DESC, votable_id ASC.
     */
    private function assignRanks(string $ownerType, int $ownerId, int $listId): void
    {
        $rows = ItemRanking::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('list_id', $listId)
            ->orderByDesc('aggregate_score')
            ->orderByDesc('total_comparisons')
            ->orderBy('votable_id')
            ->get(['id']);

        if ($rows->isEmpty()) {
            return;
        }

        $ranks = RankAssigner::assignSequential($rows);

        // Chunk the write so a large ledger does not build one oversized CASE/IN.
        foreach (array_chunk($ranks, 1000, true) as $chunk) {
            $case = 'CASE id';
            foreach ($chunk as $id => $rank) {
                $case .= " WHEN {$id} THEN {$rank}";
            }
            $case .= ' END';

            DB::table(VotingTables::itemRankings())
                ->whereIn('id', array_keys($chunk))
                ->update(['global_rank' => DB::raw($case)]);
        }
    }

    /**
     * Per-votable win/total counts from the owner's ACTIVE, DECIDED ballots in
     * this ledger.
     *
     * Soft-deleted ballots and soft-deleted sessions fall away via their
     * SoftDeletes global scopes; only decided ballots contribute (a skip carries
     * no decision). Keyed `"{votable_type}#{votable_id}"`.
     *
     * @return array<string, array{wins: int, total: int}>
     */
    private function aggregateActiveBallots(string $ownerType, int $ownerId, int $listId): array
    {
        $sessionIds = VotingSession::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('list_id', $listId)
            ->pluck('id');

        if ($sessionIds->isEmpty()) {
            return [];
        }

        // Ballot's SoftDeletes global scope excludes soft-deleted ballots here.
        $ballotIds = Ballot::query()
            ->whereIn('voting_session_id', $sessionIds)
            ->where('status', Ballot::STATUS_DECIDED)
            ->pluck('id');

        if ($ballotIds->isEmpty()) {
            return [];
        }

        $rows = BallotItem::query()
            ->whereIn('ballot_id', $ballotIds)
            ->groupBy('votable_type', 'votable_id')
            ->select([
                'votable_type',
                'votable_id',
                DB::raw('COUNT(*) as total_comparisons'),
                DB::raw('SUM(CASE WHEN score > 0 THEN 1 ELSE 0 END) as wins'),
            ])
            ->get();

        $aggregates = [];
        foreach ($rows as $row) {
            $aggregates[$row->votable_type.'#'.$row->votable_id] = [
                'wins' => (int) $row->wins,
                'total' => (int) $row->total_comparisons,
            ];
        }

        return $aggregates;
    }
}
