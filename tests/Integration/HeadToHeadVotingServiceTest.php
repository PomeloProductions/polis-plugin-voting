<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Integration;

use App\Models\Candidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Models\BallotItem;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Services\ComparisonPairKey;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Support\VotableItem;
use Polis\Plugin\Voting\Tests\Application\ApplicationTestCase;

/**
 * Integration coverage for the generic engine against a real DB, exercising the
 * session -> compare -> vote -> ranking flow: persistent list ranking, the
 * cross-list (allow_same_list = false) case and the ephemeral case. All are the
 * SAME head_to_head mechanism keyed on a ledger (list_id) — the plugin owns no
 * consumer "systems".
 */
final class HeadToHeadVotingServiceTest extends ApplicationTestCase
{
    use RefreshDatabase;

    private HeadToHeadVotingService $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new HeadToHeadVotingService;
    }

    /**
     * @return array<int, VotableItem>
     */
    private function candidates(int $count, ?int $listId = null): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $c = Candidate::create(['title' => "Item {$i}", 'list_id' => $listId]);
            $items[] = new VotableItem(Candidate::class, $c->id, $listId);
        }

        return $items;
    }

    // ---- Persistent list ranking -------------------------------------

    public function test_persists_session_and_rankings(): void
    {
        $items = $this->candidates(4);

        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $this->assertDatabaseHas((new VotingSession)->getTable(), [
            'id' => $session->id,
            'voting_method' => 'head_to_head',
            'list_id' => 1,
            'status' => 'active',
        ]);
        // Defaults: persistent (not ephemeral), same-list pairs allowed.
        $this->assertFalse((bool) $session->is_ephemeral);
        $this->assertTrue((bool) $session->allow_same_list);
        // A ranking row exists for each candidate (persistent session).
        $this->assertSame(4, ItemRanking::query()->where('owner_id', 1)->where('list_id', 1)->count());
    }

    /**
     * Re-seeding the same (owner, list_id) must be safe and row-stable.
     *
     * The ranking seed is a read-then-write (filter out rows that already exist,
     * insert the rest) that is NOT atomic, so two sessions starting on the same
     * ledger concurrently can both compute the same insert set and race the
     * owner+votable+list unique index — the loser previously 500'd. The seed now
     * `insertOrIgnore`s, so a row that already exists is tolerated rather than
     * fatal. This locks that contract: a second start over the same items leaves
     * exactly one ranking row per candidate and never throws.
     */
    public function test_restarting_the_same_ledger_is_idempotent_and_does_not_duplicate_rankings(): void
    {
        $items = $this->candidates(4);

        $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);
        // Second start on the same owner + ledger with the same pool — the rows
        // already exist. Must not throw and must not duplicate.
        $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $this->assertSame(4, ItemRanking::query()->where('owner_id', 1)->where('list_id', 1)->count());
    }

    public function test_method_defaults_to_head_to_head_for_the_session(): void
    {
        $items = $this->candidates(2);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $this->assertSame(VotingMethod::HEAD_TO_HEAD, $session->method);
    }

    public function test_vote_records_normalized_comparison_and_updates_both_rankings(): void
    {
        $items = $this->candidates(2);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $pair = $this->engine->nextComparison($session);
        $this->assertNotNull($pair);

        $this->engine->recordVote($session, $pair[0], $pair[1]);

        // Exactly one ballot with two scored items (winner = 1, loser = 0).
        $ballot = Ballot::query()->firstOrFail();
        $this->assertSame(Ballot::STATUS_DECIDED, $ballot->status);
        $this->assertSame(2, $ballot->ballotItems()->count());

        $winnerItem = $ballot->winner();
        $this->assertNotNull($winnerItem);
        $this->assertSame($pair[0]->id, $winnerItem->votable_id);
        $this->assertEqualsWithDelta(1.0, (float) $winnerItem->score, 1e-9);

        $loserItem = $ballot->ballotItems()->where('votable_id', $pair[1]->id)->firstOrFail();
        $this->assertEqualsWithDelta(0.0, (float) $loserItem->score, 1e-9);

        // pair_key is the sorted set of handles (order-independent dedup handle).
        $expectedKey = collect([$pair[0]->handle(), $pair[1]->handle()])->sort()->implode('|');
        $this->assertSame($expectedKey, $ballot->pair_key);

        $winner = ItemRanking::query()->where('votable_id', $pair[0]->id)->firstOrFail();
        $loser = ItemRanking::query()->where('votable_id', $pair[1]->id)->firstOrFail();

        $this->assertSame(1, $winner->wins);
        $this->assertSame(1, $winner->total_comparisons);
        $this->assertEqualsWithDelta(1.0, (float) $winner->aggregate_score, 1e-9);
        $this->assertSame(0, $loser->wins);
        $this->assertSame(1, $loser->total_comparisons);
        $this->assertEqualsWithDelta(0.0, (float) $loser->aggregate_score, 1e-9);
    }

    public function test_winner_order_does_not_change_stored_pair(): void
    {
        $items = $this->candidates(2);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        // Vote with items in one order, then (after force-clear) the other — the
        // stored pair_key (the dedup handle) is identical either way.
        $this->engine->recordVote($session, $items[0], $items[1]);
        $first = Ballot::query()->firstOrFail()->pair_key;

        BallotItem::query()->forceDelete();
        Ballot::query()->forceDelete();
        $this->engine->recordVote($session, $items[1], $items[0]);
        $second = Ballot::query()->firstOrFail()->pair_key;

        $this->assertSame($first, $second);
    }

    public function test_revoting_same_pair_replaces_not_duplicates(): void
    {
        $items = $this->candidates(2);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $this->engine->recordVote($session, $items[0], $items[1]);
        $this->engine->recordVote($session, $items[1], $items[0]);

        // Revoting the same set replaces the ballot (and its items) rather than
        // appending a duplicate.
        $this->assertSame(1, Ballot::query()->count());
        $this->assertSame(2, BallotItem::query()->count());
    }

    public function test_aggregate_score_is_win_rate_over_multiple_votes(): void
    {
        $items = $this->candidates(3);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        // item0 beats item1 and item2 -> 2/2 = 1.0.
        $this->engine->recordVote($session, $items[0], $items[1]);
        $this->engine->recordVote($session, $items[0], $items[2]);

        $r = ItemRanking::query()->where('votable_id', $items[0]->id)->firstOrFail();
        $this->assertSame(2, $r->total_comparisons);
        $this->assertEqualsWithDelta(1.0, (float) $r->aggregate_score, 1e-9);
    }

    public function test_rankings_sorted_best_first(): void
    {
        $items = $this->candidates(3);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $this->engine->recordVote($session, $items[0], $items[1]); // 0 up
        $this->engine->recordVote($session, $items[0], $items[2]); // 0 up
        $this->engine->recordVote($session, $items[1], $items[2]); // 1 up over 2

        $rankings = $this->engine->rankings('user', 1, 1);
        $ids = array_map(static fn (ItemRanking $r): int => $r->votable_id, $rankings);

        $this->assertSame([$items[0]->id, $items[1]->id, $items[2]->id], $ids);
    }

    public function test_next_comparison_never_repeats_a_pair_and_exhausts(): void
    {
        $items = $this->candidates(3); // 3 possible pairs
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $seen = [];
        for ($i = 0; $i < 3; $i++) {
            $pair = $this->engine->nextComparison($session);
            $this->assertNotNull($pair, "expected a pair on iteration {$i}");
            $handles = [$pair[0]->handle(), $pair[1]->handle()];
            sort($handles);
            $key = implode('|', $handles);
            $this->assertArrayNotHasKey($key, $seen);
            $seen[$key] = true;
            $this->engine->recordVote($session, $pair[0], $pair[1]);
        }

        // All 3 pairs compared -> no more.
        $this->assertNull($this->engine->nextComparison($session));
    }

    // ---- Cross-list (allow_same_list = false) ------------------------

    public function test_cross_list_only_pairs_items_from_different_lists(): void
    {
        // Two lists of two items each.
        $listA = $this->candidates(2, listId: 10);
        $listB = $this->candidates(2, listId: 20);
        $items = array_merge($listA, $listB);

        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, [
            'list_id' => 100,
            'allow_same_list' => false,
        ]);

        // Every offered pair must straddle the two lists.
        for ($i = 0; $i < 4; $i++) {
            $pair = $this->engine->nextComparison($session);
            if ($pair === null) {
                break;
            }
            $this->assertNotSame(
                $pair[0]->listId,
                $pair[1]->listId,
                'cross-list must never pair two same-list items',
            );
            $this->engine->recordVote($session, $pair[0], $pair[1]);
        }
    }

    public function test_cross_list_persists_rankings(): void
    {
        $items = array_merge($this->candidates(1, 10), $this->candidates(1, 20));
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, [
            'list_id' => 100,
            'allow_same_list' => false,
        ]);

        $pair = $this->engine->nextComparison($session);
        $this->assertNotNull($pair);
        $this->engine->recordVote($session, $pair[0], $pair[1]);

        $this->assertSame(2, ItemRanking::query()->where('list_id', 100)->count());
    }

    // ---- Ephemeral ---------------------------------------------------

    public function test_ephemeral_does_not_persist_rankings(): void
    {
        $items = $this->candidates(3);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, [
            'list_id' => 50,
            'ephemeral' => true,
        ]);

        $pair = $this->engine->nextComparison($session);
        $this->assertNotNull($pair);
        $this->engine->recordVote($session, $pair[0], $pair[1]);

        // Ephemeral session writes no ranking rows.
        $this->assertSame(0, ItemRanking::query()->where('list_id', 50)->count());
        // But the ballot itself is recorded (session state).
        $this->assertSame(1, Ballot::query()->count());
    }

    public function test_ephemeral_clears_prior_ephemeral_rankings_on_start(): void
    {
        // Seed a stale ephemeral ranking row in the ledger.
        ItemRanking::query()->create([
            'owner_type' => 'user', 'owner_id' => 1,
            'votable_type' => Candidate::class, 'votable_id' => 999,
            'list_id' => 50, 'wins' => 3, 'total_comparisons' => 3, 'aggregate_score' => 1.0,
        ]);

        $items = $this->candidates(2);
        $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, [
            'list_id' => 50,
            'ephemeral' => true,
        ]);

        $this->assertSame(0, ItemRanking::query()->where('list_id', 50)->count());
    }

    // ---- Ballot / score model ----------------------------------------

    public function test_vote_records_first_shown_and_rank_positions(): void
    {
        $items = $this->candidates(2);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        // items[1] was shown first in the UI; items[0] won.
        $this->engine->recordVote($session, $items[0], $items[1], firstShown: $items[1]);

        $ballot = Ballot::query()->firstOrFail();
        $this->assertSame($items[1]->type, $ballot->first_shown_votable_type);
        $this->assertSame($items[1]->id, $ballot->first_shown_votable_id);

        // Winner is position 0, loser position 1; was_first_shown flags the loser.
        $winnerItem = $ballot->ballotItems()->where('votable_id', $items[0]->id)->firstOrFail();
        $loserItem = $ballot->ballotItems()->where('votable_id', $items[1]->id)->firstOrFail();
        $this->assertSame(0, $winnerItem->position);
        $this->assertFalse($winnerItem->was_first_shown);
        $this->assertSame(1, $loserItem->position);
        $this->assertTrue($loserItem->was_first_shown);
    }

    public function test_skipped_set_records_pair_key_and_is_not_offered_again(): void
    {
        $items = $this->candidates(2);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $pair = $this->engine->nextComparison($session);
        $this->assertNotNull($pair);
        $this->engine->skip($session, $pair[0], $pair[1]);

        $skip = Ballot::query()->firstOrFail();
        $this->assertSame(Ballot::STATUS_SKIPPED, $skip->status);
        $this->assertNotNull($skip->pair_key);
        $this->assertSame(0, BallotItem::query()->count());

        // Only one possible pair, and it is skipped -> nothing more to offer.
        $this->assertNull($this->engine->nextComparison($session));
    }

    public function test_voting_a_previously_skipped_set_replaces_the_skip_ballot(): void
    {
        $items = $this->candidates(2);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $this->engine->skip($session, $items[0], $items[1]);
        $this->engine->recordVote($session, $items[0], $items[1]);

        // The skip is replaced (same pair_key), leaving exactly one decided ballot.
        $this->assertSame(1, Ballot::query()->count());
        $ballot = Ballot::query()->firstOrFail();
        $this->assertSame(Ballot::STATUS_DECIDED, $ballot->status);
        $this->assertSame(2, $ballot->ballotItems()->count());
    }

    public function test_winner_is_null_for_an_all_zero_ballot(): void
    {
        $items = $this->candidates(2);
        $session = $this->engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $ballot = Ballot::query()->create([
            'voting_session_id' => $session->id,
            'status' => Ballot::STATUS_DECIDED,
            'pair_key' => collect($items)->map->handle()->sort()->implode('|'),
        ]);
        foreach ($items as $position => $item) {
            BallotItem::query()->create([
                'ballot_id' => $ballot->id,
                'votable_type' => $item->type,
                'votable_id' => $item->id,
                'score' => 0,
                'position' => $position,
            ]);
        }

        // No positive score -> no winner.
        $this->assertNull($ballot->winner());
    }

    /**
     * The ballot/score model generalizes head-to-head (2 items) to variable
     * arity: a ranked-choice ballot is N items each carrying a positional score,
     * and the "winner" is simply the highest score (no winner column).
     */
    public function test_n_item_ballot_stores_positional_scores_and_resolves_winner(): void
    {
        $items = $this->candidates(4);
        $session = $this->engine->startSession('user', 1, VotingMethod::RANKED_CHOICE, $items, ['list_id' => 1]);

        $pairKey = collect($items)->map->handle()->sort()->implode('|');
        $ballot = Ballot::query()->create([
            'voting_session_id' => $session->id,
            'status' => Ballot::STATUS_DECIDED,
            'pair_key' => $pairKey,
        ]);

        // First place scores highest; one fractional score to prove decimal(10,6)
        // precision round-trips.
        $scores = [4.0, 3.5, 2.25, 0.333333];
        foreach ($items as $position => $item) {
            BallotItem::query()->create([
                'ballot_id' => $ballot->id,
                'votable_type' => $item->type,
                'votable_id' => $item->id,
                'score' => $scores[$position],
                'position' => $position,
            ]);
        }

        $this->assertSame(4, $ballot->ballotItems()->count());

        $winner = $ballot->winner();
        $this->assertNotNull($winner);
        $this->assertSame($items[0]->id, $winner->votable_id);
        $this->assertEqualsWithDelta(4.0, (float) $winner->score, 1e-9);

        // Fractional score survives the decimal(10,6) round-trip.
        $last = $ballot->ballotItems()->where('votable_id', $items[3]->id)->firstOrFail();
        $this->assertEqualsWithDelta(0.333333, (float) $last->score, 1e-9);

        // The pair_key is the full, order-independent set handle (N votables).
        $reordered = ComparisonPairKey::forVotables($items[3], $items[0], $items[2], $items[1]);
        $this->assertSame($pairKey, $reordered);
    }
}
