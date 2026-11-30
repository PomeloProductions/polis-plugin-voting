<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Integration;

use App\Models\Candidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Polis\Plugin\Voting\Contracts\IncrementableStatistic;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Support\VotableItem;
use Polis\Plugin\Voting\Tests\Application\ApplicationTestCase;

/**
 * recordVote applies the consumer's per-item SCORE / COUNT statistics generically:
 * each decided ballot adds the item's score to its score-stats and +1 to its
 * count-stats, and a re-vote over the same pair reverts the superseded ballot's
 * contributions first — so the running tallies net out to only the latest outcome.
 * The engine is agnostic: it only applies the deltas the consumer passes in.
 */
final class BallotStatisticIncrementTest extends ApplicationTestCase
{
    use RefreshDatabase;

    private HeadToHeadVotingService $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new HeadToHeadVotingService;
    }

    public function test_record_vote_applies_score_and_count_deltas_per_item(): void
    {
        $a = Candidate::create(['title' => 'A']);
        $b = Candidate::create(['title' => 'B']);
        $va = new VotableItem(Candidate::class, $a->id);
        $vb = new VotableItem(Candidate::class, $b->id);

        $scoreA = $this->stat();
        $countA = $this->stat();
        $scoreB = $this->stat();
        $countB = $this->stat();

        $itemStatistics = [
            $va->handle() => ['score' => [$scoreA], 'count' => [$countA]],
            $vb->handle() => ['score' => [$scoreB], 'count' => [$countB]],
        ];

        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, [$va, $vb], ['list_id' => 1]);

        // A beats B.
        $this->engine->recordVote($session, $va, $vb, null, $itemStatistics);

        $this->assertSame(1.0, $scoreA->sum, 'winner score += 1');
        $this->assertSame(1.0, $countA->sum, 'winner count += 1');
        $this->assertSame(0.0, $scoreB->sum, 'loser score += 0');
        $this->assertSame(1.0, $countB->sum, 'loser count += 1');
    }

    public function test_revote_reverts_the_superseded_ballot_then_applies_the_new_one(): void
    {
        $a = Candidate::create(['title' => 'A']);
        $b = Candidate::create(['title' => 'B']);
        $va = new VotableItem(Candidate::class, $a->id);
        $vb = new VotableItem(Candidate::class, $b->id);

        $scoreA = $this->stat();
        $countA = $this->stat();
        $scoreB = $this->stat();
        $countB = $this->stat();

        $itemStatistics = [
            $va->handle() => ['score' => [$scoreA], 'count' => [$countA]],
            $vb->handle() => ['score' => [$scoreB], 'count' => [$countB]],
        ];

        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, [$va, $vb], ['list_id' => 1]);

        // A beats B, then re-vote the SAME pair the other way: B beats A.
        $this->engine->recordVote($session, $va, $vb, null, $itemStatistics);
        $this->engine->recordVote($session, $vb, $va, null, $itemStatistics);

        // Net tallies reflect ONLY the latest outcome (B beat A): one comparison each.
        $this->assertSame(0.0, $scoreA->sum, 'A score nets to 0 after losing the re-vote');
        $this->assertSame(1.0, $countA->sum, 'A still has exactly one comparison');
        $this->assertSame(1.0, $scoreB->sum, 'B score nets to its single win');
        $this->assertSame(1.0, $countB->sum, 'B still has exactly one comparison');
    }

    /**
     * An in-memory IncrementableStatistic that just accumulates the deltas applied
     * to it — the generic seam HSC's concrete target_statistics counter implements.
     */
    private function stat(): IncrementableStatistic
    {
        return new class implements IncrementableStatistic
        {
            public float $sum = 0.0;

            public function applyDelta(float $delta): void
            {
                $this->sum += $delta;
            }
        };
    }
}
