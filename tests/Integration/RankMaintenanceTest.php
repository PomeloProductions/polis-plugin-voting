<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Integration;

use App\Models\Candidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Polis\Plugin\Voting\Enums\VotingSystem;
use Polis\Plugin\Voting\Jobs\ReconcileItemRankingsJob;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Services\RankMaintainer;
use Polis\Plugin\Voting\Support\VotableItem;
use Polis\Plugin\Voting\Tests\Application\ApplicationTestCase;

/**
 * Persisted, INCREMENTAL item placement: a changed item is shifted to its new
 * ordinal by renumbering only the contiguous band it crossed, the backfill
 * assigns a dense 1..N from scratch, and the reconciliation job repairs drift.
 */
final class RankMaintenanceTest extends ApplicationTestCase
{
    use RefreshDatabase;

    private RankMaintainer $maintainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maintainer = new RankMaintainer;
    }

    /**
     * Seed a ranking row with an explicit score. votable_id doubles as a stable
     * identity so the strict ordering (and its tie-break) is deterministic.
     */
    private function seedRanking(int $votableId, float $score, int $total = 10, ?int $listId = null): ItemRanking
    {
        return ItemRanking::query()->create([
            'owner_type' => 'user',
            'owner_id' => 1,
            'votable_type' => Candidate::class,
            'votable_id' => $votableId,
            'voting_type' => 'my_list',
            'list_id' => $listId,
            'wins' => (int) round($score * $total),
            'total_comparisons' => $total,
            'aggregate_score' => $score,
        ]);
    }

    /**
     * @return array<int, int> votable_id => stored global_rank
     */
    private function globalRanks(): array
    {
        $out = [];
        foreach (ItemRanking::query()->get() as $row) {
            $out[$row->votable_id] = $row->global_rank;
        }
        ksort($out);

        return $out;
    }

    /**
     * The correct dense 1..N ordinal from a FULL re-sort of the current scores,
     * under `aggregate_score DESC, total_comparisons DESC, votable_id ASC`.
     *
     * @return array<int, int> votable_id => expected rank
     */
    private function fullResortRanks(): array
    {
        $rows = ItemRanking::query()
            ->orderByDesc('aggregate_score')
            ->orderByDesc('total_comparisons')
            ->orderBy('votable_id')
            ->get();

        $expected = [];
        $rank = 1;
        foreach ($rows as $row) {
            $expected[$row->votable_id] = $rank++;
        }
        ksort($expected);

        return $expected;
    }

    // ---- Incremental neighbour shift ---------------------------------

    public function test_up_move_shifts_only_the_crossed_band_and_matches_full_resort(): void
    {
        // Ranks 1..6 by descending score (ids 1..6).
        foreach ([1 => 0.90, 2 => 0.80, 3 => 0.70, 4 => 0.60, 5 => 0.50, 6 => 0.40] as $id => $score) {
            $this->seedRanking($id, $score);
        }
        $this->maintainer->backfill('user', 1, 'my_list');
        $this->assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6], $this->globalRanks());

        // Item 6 (rank 6) jumps to score 0.75 -> new rank 3 (between 0.80 and 0.70).
        $mover = ItemRanking::query()->where('votable_id', 6)->firstOrFail();
        $mover->aggregate_score = 0.75;
        $mover->save();
        $this->maintainer->applyMove($mover);

        $ranks = $this->globalRanks();

        // Equals a full re-sort of the new scores.
        $this->assertSame($this->fullResortRanks(), $ranks);
        // (keys sorted by votable_id) id6 moved to rank 3; ids 3,4,5 shifted +1.
        $this->assertSame([1 => 1, 2 => 2, 3 => 4, 4 => 5, 5 => 6, 6 => 3], $ranks);

        // Items OUTSIDE the crossed band [3..6] kept their exact prior rank: the
        // two items ranked above the insertion point never moved.
        $this->assertSame(1, $ranks[1]);
        $this->assertSame(2, $ranks[2]);
    }

    public function test_down_move_shifts_only_the_crossed_band_and_matches_full_resort(): void
    {
        foreach ([1 => 0.90, 2 => 0.80, 3 => 0.70, 4 => 0.60, 5 => 0.50, 6 => 0.40] as $id => $score) {
            $this->seedRanking($id, $score);
        }
        $this->maintainer->backfill('user', 1, 'my_list');

        // Item 1 (rank 1) drops to 0.45 -> new rank 5 (between 0.50 and 0.40).
        $mover = ItemRanking::query()->where('votable_id', 1)->firstOrFail();
        $mover->aggregate_score = 0.45;
        $mover->save();
        $this->maintainer->applyMove($mover);

        $ranks = $this->globalRanks();

        $this->assertSame($this->fullResortRanks(), $ranks);
        $this->assertSame([1 => 5, 2 => 1, 3 => 2, 4 => 3, 5 => 4, 6 => 6], $ranks);

        // Item 6 sat below the crossed band [1..5] and kept its exact prior rank.
        $this->assertSame(6, $ranks[6]);
    }

    public function test_two_item_winner_loser_vote_keeps_ranks_consistent_with_full_resort(): void
    {
        $engine = new HeadToHeadVotingService;
        $items = [];
        for ($i = 1; $i <= 6; $i++) {
            $c = Candidate::create(['title' => "C{$i}"]);
            $items[$i] = new VotableItem(Candidate::class, $c->id);
        }
        $session = $engine->startSession('user', 1, VotingSystem::LIST_RANKING, 'my_list', array_values($items));

        // Establish a spread of scores.
        $engine->recordVote($session, $items[1], $items[2]);
        $engine->recordVote($session, $items[1], $items[3]);
        $engine->recordVote($session, $items[2], $items[3]);
        $engine->recordVote($session, $items[4], $items[5]);

        // A fresh winner+loser vote: both items move (winner up, loser down).
        $engine->recordVote($session, $items[6], $items[1]);

        // After the two single-item shifts, every stored rank equals a full
        // re-sort of the final scores (global, strict 1..N).
        $expected = $this->fullResortRanks();
        $actual = [];
        foreach (ItemRanking::query()->get() as $row) {
            $actual[$row->votable_id] = $row->global_rank;
        }
        ksort($actual);

        $this->assertSame($expected, $actual);
        // Ranks are a dense 1..6 permutation (no gaps, no ties).
        $this->assertSame(range(1, 6), collect($actual)->sort()->values()->all());
    }

    // ---- Backfill ----------------------------------------------------

    public function test_backfill_assigns_dense_global_and_per_list_ordinals(): void
    {
        // Two lists interleaved by score; ranks start null.
        $this->seedRanking(1, 0.90, listId: 10);
        $this->seedRanking(2, 0.80, listId: 20);
        $this->seedRanking(3, 0.70, listId: 10);
        $this->seedRanking(4, 0.60, listId: 20);
        $this->seedRanking(5, 0.50, listId: 10);

        foreach (ItemRanking::query()->get() as $row) {
            $this->assertNull($row->global_rank);
            $this->assertNull($row->list_rank);
        }

        $this->maintainer->backfill('user', 1, 'my_list');

        // Global: strict 1..5 by score.
        $this->assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5], $this->globalRanks());

        // Per list: dense 1..N within each list_id, in global order.
        $listRanks = [];
        foreach (ItemRanking::query()->get() as $row) {
            $listRanks[$row->votable_id] = $row->list_rank;
        }
        $this->assertSame(1, $listRanks[1]); // list 10: ids 1,3,5
        $this->assertSame(2, $listRanks[3]);
        $this->assertSame(3, $listRanks[5]);
        $this->assertSame(1, $listRanks[2]); // list 20: ids 2,4
        $this->assertSame(2, $listRanks[4]);
    }

    // ---- Reconciliation job ------------------------------------------

    public function test_reconciliation_job_repairs_a_corrupted_rank(): void
    {
        foreach ([1 => 0.90, 2 => 0.80, 3 => 0.70, 4 => 0.60] as $id => $score) {
            $this->seedRanking($id, $score);
        }
        $this->maintainer->backfill('user', 1, 'my_list');
        $this->assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4], $this->globalRanks());

        // Artificially corrupt one row's stored rank (simulate drift).
        ItemRanking::query()->where('votable_id', 2)->update(['global_rank' => 99]);
        $this->assertSame(99, ItemRanking::query()->where('votable_id', 2)->value('global_rank'));

        (new ReconcileItemRankingsJob('user', 1, 'my_list'))->handle($this->maintainer);

        $this->assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4], $this->globalRanks());
    }

    public function test_reconciliation_job_is_unique_per_owner_and_voting_type(): void
    {
        $job = new ReconcileItemRankingsJob('user', 7, 'picks');
        $this->assertSame('user|7|picks', $job->uniqueId());
        $this->assertSame('voting-rankings', $job->queue);
    }
}
