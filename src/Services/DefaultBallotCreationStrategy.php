<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Services;

use Polis\Plugin\Voting\Contracts\BallotCreationStrategy;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Support\VotableItem;

/**
 * The package's TRIVIAL default ballot creation strategy.
 *
 * For a head-to-head session it offers a random eligible pair drawn from the
 * session's pinned items, honouring the session's `allow_same_list` flag (two
 * items from the same list may be paired only when it is not false), and skipping
 * any pair already decided or skipped in this session. The session is exhausted
 * when no new eligible pair remains.
 *
 * It is DELIBERATELY minimal: smarter selection (score proximity, exposure
 * balancing, focus items, tournaments, find-the-best, …) is a CONSUMER concern.
 * A consumer binds its own {@see BallotCreationStrategy}; the engine persists
 * whatever set this returns.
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

        $allowSameList = $this->allowsSameListComparisons($session);
        $compared = $this->comparedHandles($session);

        // Enumerate eligible, uncompared pairs and pick one at random. Order
        // within the pool is shuffled so selection is not positionally biased.
        $candidates = [];
        $indices = array_keys($pool);
        shuffle($indices);

        foreach ($indices as $i) {
            foreach ($indices as $j) {
                if ($j <= $i) {
                    continue;
                }
                $a = $pool[$i];
                $b = $pool[$j];

                if (! $this->isEligiblePair($a, $b, $allowSameList)) {
                    continue;
                }
                if (isset($compared[$this->pairKey($a, $b)])) {
                    continue;
                }

                $candidates[] = [$a, $b];
            }
        }

        if ($candidates === []) {
            return null;
        }

        return $candidates[array_rand($candidates)];
    }

    /**
     * Whether two items may be paired: never the same item, and — when the
     * session opts out of same-list pairs — never two items from the same list.
     */
    protected function isEligiblePair(VotableItem $a, VotableItem $b, bool $allowSameList): bool
    {
        if ($a->equals($b)) {
            return false;
        }

        if (! $allowSameList
            && $a->listId !== null
            && $b->listId !== null
            && $a->listId === $b->listId) {
            return false;
        }

        return true;
    }

    /**
     * Same-list pairs are allowed unless the session explicitly set the flag to
     * false.
     */
    protected function allowsSameListComparisons(VotingSession $session): bool
    {
        return $session->allow_same_list ?? true;
    }

    /**
     * The session's pinned candidate pool.
     *
     * @return array<int, VotableItem>
     */
    protected function pool(VotingSession $session): array
    {
        $pool = $session->items ?? [];

        return array_values(array_map(
            static fn (array $i): VotableItem => VotableItem::fromArray($i),
            $pool,
        ));
    }

    /**
     * The set of already-decided/skipped ballot keys in this session, keyed by
     * `pair_key`. Soft-deleted (undone) ballots are excluded, so an undone set is
     * free to be offered again.
     *
     * @return array<string, true>
     */
    protected function comparedHandles(VotingSession $session): array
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
     * Order-independent pair_key across the SET of polymorphic votables.
     */
    protected function pairKey(VotableItem ...$items): string
    {
        return ComparisonPairKey::forVotables(...$items);
    }
}
