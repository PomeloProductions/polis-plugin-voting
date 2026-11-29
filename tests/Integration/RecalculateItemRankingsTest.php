<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Integration;

use App\Models\Candidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Polis\Plugin\Voting\Contracts\RankingRecalculator;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Models\BallotItem;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Services\RecalculateItemRankings;
use Polis\Plugin\Voting\Support\VotableItem;
use Polis\Plugin\Voting\Tests\Application\ApplicationTestCase;

/**
 * {@see RecalculateItemRankings} rebuilds the owner's ranking tallies purely from
 * the ACTIVE (non-soft-deleted) ballot ledger: soft-deleting ballots drops the
 * head-to-heads they carried, and the recompute re-derives every row's
 * wins / total_comparisons / aggregate_score from what survives — the engine-level
 * primitive behind the consumer's drop-while-out cascade.
 */
final class RecalculateItemRankingsTest extends ApplicationTestCase
{
    use RefreshDatabase;

    private HeadToHeadVotingService $engine;

    private RecalculateItemRankings $recalculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new HeadToHeadVotingService;
        $this->recalculator = new RecalculateItemRankings;
    }

    /**
     * @return array{wins: int, total: int, score: float}
     */
    private function tally(int $votableId): array
    {
        $row = ItemRanking::query()
            ->where('votable_type', Candidate::class)
            ->where('votable_id', $votableId)
            ->firstOrFail();

        return [
            'wins' => (int) $row->wins,
            'total' => (int) $row->total_comparisons,
            'score' => (float) $row->aggregate_score,
        ];
    }

    /**
     * Soft-delete every ballot that carries a ballot_item for the given votable.
     */
    private function softDeleteBallotsInvolving(int $votableId): int
    {
        $ballotIds = BallotItem::query()
            ->where('votable_type', Candidate::class)
            ->where('votable_id', $votableId)
            ->pluck('ballot_id')
            ->unique()
            ->all();

        // Ballot uses SoftDeletes, so delete() sets deleted_at (does not hard-delete).
        return Ballot::query()->whereIn('id', $ballotIds)->delete();
    }

    public function test_recompute_reflects_only_active_ballots(): void
    {
        // Three candidates; a transitive preference A > B > C.
        $a = Candidate::create(['title' => 'A']);
        $b = Candidate::create(['title' => 'B']);
        $c = Candidate::create(['title' => 'C']);

        $va = new VotableItem(Candidate::class, $a->id);
        $vb = new VotableItem(Candidate::class, $b->id);
        $vc = new VotableItem(Candidate::class, $c->id);

        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, [$va, $vb, $vc], ['list_id' => 1]);
        $this->engine->recordVote($session, $va, $vb);
        $this->engine->recordVote($session, $va, $vc);
        $this->engine->recordVote($session, $vb, $vc);

        // Baseline: A 2/2, B 1/2, C 0/2.
        $this->assertSame(['wins' => 2, 'total' => 2, 'score' => 1.0], $this->tally($a->id));
        $this->assertSame(['wins' => 1, 'total' => 2, 'score' => 0.5], $this->tally($b->id));
        $this->assertSame(['wins' => 0, 'total' => 2, 'score' => 0.0], $this->tally($c->id));

        // C leaves the list: soft-delete both ballots it took part in (A-C, B-C).
        $this->assertSame(2, $this->softDeleteBallotsInvolving($c->id));
        $this->assertSame(1, Ballot::query()->count(), 'only the A-B ballot stays active');
        $this->assertSame(3, Ballot::withTrashed()->count(), 'nothing is hard-deleted');

        // Recompute via the container-bound contract (proves the binding resolves).
        $resolved = $this->app->make(RankingRecalculator::class);
        $this->assertInstanceOf(RecalculateItemRankings::class, $resolved);
        $resolved->recalculate('user', 1, 1);

        // Only the A-B ballot counts now: A 1/1, B 0/1, C drops to a zero row.
        $this->assertSame(['wins' => 1, 'total' => 1, 'score' => 1.0], $this->tally($a->id));
        $this->assertSame(['wins' => 0, 'total' => 1, 'score' => 0.0], $this->tally($b->id));
        $this->assertSame(['wins' => 0, 'total' => 0, 'score' => 0.0], $this->tally($c->id));

        // Dense strict global ordinals reassigned over the scope (A best).
        $this->assertSame(1, (int) ItemRanking::query()->where('votable_id', $a->id)->value('global_rank'));
        $ranks = ItemRanking::query()->pluck('global_rank')->map(static fn ($r): int => (int) $r)->sort()->values()->all();
        $this->assertSame([1, 2, 3], $ranks, 'ranks stay a dense 1..N permutation');
    }

    public function test_restoring_soft_deleted_ballots_recovers_the_scores(): void
    {
        $a = Candidate::create(['title' => 'A']);
        $b = Candidate::create(['title' => 'B']);
        $c = Candidate::create(['title' => 'C']);

        $va = new VotableItem(Candidate::class, $a->id);
        $vb = new VotableItem(Candidate::class, $b->id);
        $vc = new VotableItem(Candidate::class, $c->id);

        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, [$va, $vb, $vc], ['list_id' => 1]);
        $this->engine->recordVote($session, $va, $vb);
        $this->engine->recordVote($session, $va, $vc);
        $this->engine->recordVote($session, $vb, $vc);

        $this->softDeleteBallotsInvolving($c->id);
        $this->recalculator->recalculate('user', 1, 1);
        $this->assertSame(['wins' => 1, 'total' => 1, 'score' => 1.0], $this->tally($a->id));
        $this->assertSame(['wins' => 0, 'total' => 0, 'score' => 0.0], $this->tally($c->id));

        // C returns: restore its ballots, recompute — the full baseline is back.
        Ballot::onlyTrashed()->restore();
        $this->recalculator->recalculate('user', 1, 1);

        $this->assertSame(['wins' => 2, 'total' => 2, 'score' => 1.0], $this->tally($a->id));
        $this->assertSame(['wins' => 1, 'total' => 2, 'score' => 0.5], $this->tally($b->id));
        $this->assertSame(['wins' => 0, 'total' => 2, 'score' => 0.0], $this->tally($c->id));
    }

    public function test_skipped_ballots_never_count(): void
    {
        $a = Candidate::create(['title' => 'A']);
        $b = Candidate::create(['title' => 'B']);

        $va = new VotableItem(Candidate::class, $a->id);
        $vb = new VotableItem(Candidate::class, $b->id);

        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, [$va, $vb], ['list_id' => 1]);
        $this->engine->skip($session, $va, $vb);

        $this->recalculator->recalculate('user', 1, 1);

        // A skip records a ballot but no decision, so it contributes nothing.
        $this->assertSame(['wins' => 0, 'total' => 0, 'score' => 0.0], $this->tally($a->id));
        $this->assertSame(['wins' => 0, 'total' => 0, 'score' => 0.0], $this->tally($b->id));
    }
}
