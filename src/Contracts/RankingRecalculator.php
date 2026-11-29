<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Contracts;

use Illuminate\Database\Eloquent\SoftDeletes;
use Polis\Plugin\Voting\Models\ItemRanking;

/**
 * Rebuilds an owner's persisted {@see ItemRanking}
 * rows for one ledger (`list_id`) from scratch, reading ONLY the active
 * (non-soft-deleted) ballots.
 *
 * This is the "recompute everything from the ledger" operation a consumer reaches
 * for when a BATCH of ballots changes availability out-of-band — e.g. a consumer
 * soft-deletes a swath of ballots because a votable left a list (drop-while-out),
 * then restores them when it returns. Because soft-deleted ballots are excluded
 * by the {@see SoftDeletes} global scope, the
 * rebuilt tallies reflect exactly the ballots currently counting.
 *
 * Bound by the plugin (consumer override wins), so a consumer resolves it from the
 * container rather than reaching into the concrete service.
 */
interface RankingRecalculator
{
    /**
     * Rebuild every ranking row for an (owner, list_id) scope from its active
     * ballots: per votable, `total_comparisons` = its ballot_items in decided,
     * non-soft-deleted ballots; `wins` = those with score > 0; `aggregate_score` =
     * wins / total. Rows with no surviving ballot drop to zero. Dense strict
     * ordinals (global_rank) are then reassigned over the scope.
     */
    public function recalculate(string $ownerType, int $ownerId, int $listId): void;
}
