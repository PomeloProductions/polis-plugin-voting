<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Integration;

use App\Models\Candidate;
use App\Models\Statistic\Statistic;
use App\Models\Statistic\TargetStatistic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Polis\Contracts\Repositories\Statistic\TargetStatisticRepositoryContract;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Models\BallotItem;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Services\VotingStatisticsRecalculator;
use Polis\Plugin\Voting\Support\VotableItem;
use Polis\Plugin\Voting\Support\VotingStatistics;
use Polis\Plugin\Voting\Tests\Application\ApplicationTestCase;
use Polis\Plugins\PluginManager;
use Polis\Repositories\Statistic\TargetStatisticRepository;

/**
 * Phase-4 acceptance: the plugin's voting tallies, declared as polis-laravel
 * Statistics, are seeded and recomputed by the generic statistic engine and
 * produce per-votable figures that match hand-computed values — AND agree with
 * the item_rankings cache for the binary head-to-head case.
 *
 * Scenario (owner user 1, voting_type `picks`, 5 candidates A..E):
 *   decided binary ballots : A>B, A>C, B>C  (winner score 1, loser 0)
 *   a SKIP                  : (D,E) — no item scores
 *   an ALL-ZERO decided     : (D,E) both score 0 — counts as participation
 *   a PENDING ballot        : (A,B) with scores — EXCLUDED by status='decided'
 *
 * Expected per votable (decided ballots only):
 *   A: completed 2, score 2, win_rate 1.0
 *   B: completed 2, score 1, win_rate 0.5
 *   C: completed 2, score 0, win_rate 0.0
 *   D: completed 1, score 0, win_rate 0.0   (only the all-zero decided ballot)
 *   E: completed 1, score 0, win_rate 0.0
 */
final class VotingStatisticsRecomputeTest extends ApplicationTestCase
{
    use RefreshDatabase;

    private HeadToHeadVotingService $engine;

    private VotingStatisticsRecalculator $recalculator;

    protected function setUp(): void
    {
        parent::setUp();

        // Stand in for the TargetStatistic repository binding a real consumer
        // gets from polis-laravel's BaseRepositoryProvider.
        $this->app->bind(
            TargetStatisticRepositoryContract::class,
            fn ($app) => new TargetStatisticRepository(new TargetStatistic, $app->make('log')),
        );

        // The plugin manager seeds the statistics at provider boot only once the
        // `statistics` table exists; RefreshDatabase migrates during setUp, so
        // seed explicitly now (idempotent).
        $this->app->make(PluginManager::class)->applyStatistics();

        $this->engine = new HeadToHeadVotingService;
        $this->recalculator = $this->app->make(VotingStatisticsRecalculator::class);
    }

    public function test_recompute_matches_hand_computed_tallies_and_the_binary_cache(): void
    {
        $owner = User::create(['name' => 'Owner']);

        [$a, $b, $c, $d, $e] = $this->candidates(5);

        $session = $this->engine->startSession(
            'user', $owner->id, VotingMethod::HEAD_TO_HEAD, [$a, $b, $c, $d, $e], ['list_id' => 100],
        );

        // Decided binary ballots (also update the item_rankings cache).
        $this->engine->recordVote($session, $a, $b);
        $this->engine->recordVote($session, $a, $c);
        $this->engine->recordVote($session, $b, $c);

        // A skip (no item scores) — must not count as participation.
        $this->engine->skip($session, $d, $e);

        // An all-zero DECIDED ballot — D and E each participate with score 0.
        $this->insertBallot($session, Ballot::STATUS_DECIDED, [[$d, 0.0], [$e, 0.0]]);

        // A PENDING ballot WITH scores — the status='decided' filter must exclude
        // it (otherwise A would read completed 3 / score 3).
        $this->insertBallot($session, Ballot::STATUS_PENDING, [[$a, 1.0], [$b, 0.0]]);

        $this->recalculator->recomputeForOwner('user', $owner->id);

        // --- The three stats seeded, derived operands resolved by name --------
        $completedStat = Statistic::query()->where('name', VotingStatistics::STAT_COMPLETED)->firstOrFail();
        $scoreStat = Statistic::query()->where('name', VotingStatistics::STAT_SCORE)->firstOrFail();
        $winRateStat = Statistic::query()->where('name', VotingStatistics::STAT_WIN_RATE)->firstOrFail();

        $this->assertSame('count', $completedStat->kind);
        $this->assertSame('count', $scoreStat->kind);
        $this->assertSame('derived', $winRateStat->kind);
        $this->assertSame(
            [$scoreStat->id, $completedStat->id],
            $winRateStat->derived_definition['operands'],
        );

        // One cell per votable (A..E) for each base stat.
        $this->assertSame(5, TargetStatistic::query()->where('statistic_id', $completedStat->id)->count());
        $this->assertSame(5, TargetStatistic::query()->where('statistic_id', $scoreStat->id)->count());

        // --- Per-votable hand-computed figures --------------------------------
        $expected = [
            [$a, 2, 2, 1.0],
            [$b, 2, 1, 0.5],
            [$c, 2, 0, 0.0],
            [$d, 1, 0, 0.0],
            [$e, 1, 0, 0.0],
        ];

        foreach ($expected as [$item, $completed, $score, $winRate]) {
            $completedCell = $this->cellForVotable($completedStat->id, $item->id, $owner->id);
            $scoreCell = $this->cellForVotable($scoreStat->id, $item->id, $owner->id);

            $this->assertNotNull($completedCell, "missing completed cell for votable {$item->id}");
            $this->assertNotNull($scoreCell, "missing score cell for votable {$item->id}");

            $this->assertEqualsWithDelta($completed, (float) $completedCell->value, 1e-9);
            $this->assertEqualsWithDelta($score, (float) $scoreCell->value, 1e-9);
            $this->assertSame(100, (int) $completedCell->result['tuple']['list_id']['value']);

            // The derived win-rate cell carries the SAME dimension_key as its
            // operand cells (no result.tuple of its own), so align on that key.
            $winCell = TargetStatistic::query()
                ->where('statistic_id', $winRateStat->id)
                ->where('target_type', 'user')
                ->where('target_id', $owner->id)
                ->where('dimension_key', $completedCell->dimension_key)
                ->first();

            $this->assertNotNull($winCell, "missing win_rate cell for votable {$item->id}");
            $this->assertEqualsWithDelta($winRate, (float) $winCell->value, 1e-9);
        }

        // --- Binary-case agreement with the item_rankings cache ---------------
        // D and E are excluded here: their all-zero ballot is not an engine vote,
        // so only A/B/C have item_rankings driven purely by binary head-to-head.
        foreach ([$a, $b, $c] as $item) {
            $ranking = ItemRanking::query()
                ->where('owner_type', 'user')
                ->where('owner_id', $owner->id)
                ->where('list_id', 100)
                ->where('votable_type', $item->type)
                ->where('votable_id', $item->id)
                ->firstOrFail();

            $completedCell = $this->cellForVotable($completedStat->id, $item->id, $owner->id);
            $scoreCell = $this->cellForVotable($scoreStat->id, $item->id, $owner->id);
            $winCell = TargetStatistic::query()
                ->where('statistic_id', $winRateStat->id)
                ->where('target_id', $owner->id)
                ->where('dimension_key', $completedCell->dimension_key)
                ->first();

            // completed == total_comparisons, score == wins, win_rate == aggregate_score.
            $this->assertSame($ranking->total_comparisons, (int) $completedCell->value);
            $this->assertSame($ranking->wins, (int) $scoreCell->value);
            $this->assertEqualsWithDelta(
                (float) $ranking->aggregate_score,
                (float) $winCell->value,
                1e-9,
            );
        }
    }

    /**
     * @return array<int, VotableItem>
     */
    private function candidates(int $count): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $candidate = Candidate::create(['title' => 'Item '.$i]);
            $items[] = new VotableItem(Candidate::class, $candidate->id);
        }

        return $items;
    }

    /**
     * Insert a ballot (and its scored items) directly, bypassing the engine, so
     * the all-zero and pending shapes can be constructed deterministically.
     *
     * @param  array<int, array{0: VotableItem, 1: float}>  $scores
     */
    private function insertBallot(VotingSession $session, string $status, array $scores): void
    {
        $ballot = new Ballot;
        $ballot->voting_session_id = $session->id;
        $ballot->status = $status;
        $ballot->save();

        $position = 0;
        foreach ($scores as [$item, $score]) {
            $ballotItem = new BallotItem;
            $ballotItem->ballot_id = $ballot->id;
            $ballotItem->votable_type = $item->type;
            $ballotItem->votable_id = $item->id;
            $ballotItem->score = $score;
            $ballotItem->position = $position++;
            $ballotItem->save();
        }
    }

    private function cellForVotable(int $statisticId, int $votableId, int $ownerId): ?TargetStatistic
    {
        return TargetStatistic::query()
            ->where('statistic_id', $statisticId)
            ->where('target_type', 'user')
            ->where('target_id', $ownerId)
            ->get()
            ->first(static fn (TargetStatistic $cell): bool => (int) ($cell->result['tuple']['votable']['id'] ?? 0) === $votableId);
    }
}
