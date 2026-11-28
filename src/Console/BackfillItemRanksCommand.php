<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Console;

use Illuminate\Console\Command;
use Polis\Plugin\Voting\Models\ItemRanking;
use Polis\Plugin\Voting\Services\RankMaintainer;

/**
 * Assigns persisted item ranks (global_rank + list_rank) across existing
 * {@see ItemRanking} data by one full ordered pass per owner + voting_type.
 *
 * Use it when migrating data created before incremental ranking, or when first
 * enabling the feature. With --owner-type/--owner-id/--voting-type it backfills a
 * single scope; with none it sweeps every distinct (owner_type, owner_id,
 * voting_type) tuple that has ranking rows.
 */
final class BackfillItemRanksCommand extends Command
{
    protected $signature = 'voting:backfill-ranks
        {--owner-type= : Restrict to this owner morph type}
        {--owner-id= : Restrict to this owner id}
        {--voting-type= : Restrict to this voting_type}';

    protected $description = 'Backfill persisted item_rankings ranks (global_rank + list_rank) by a full ordered pass.';

    public function handle(RankMaintainer $maintainer): int
    {
        $ownerType = $this->option('owner-type');
        $ownerId = $this->option('owner-id');
        $votingType = $this->option('voting-type');

        $scopes = ItemRanking::query()
            ->select('owner_type', 'owner_id', 'voting_type')
            ->when($ownerType !== null, fn ($q) => $q->where('owner_type', $ownerType))
            ->when($ownerId !== null, fn ($q) => $q->where('owner_id', (int) $ownerId))
            ->when($votingType !== null, fn ($q) => $q->where('voting_type', $votingType))
            ->distinct()
            ->get();

        foreach ($scopes as $scope) {
            $maintainer->backfill($scope->owner_type, (int) $scope->owner_id, $scope->voting_type);
        }

        $this->info("Backfilled ranks for {$scopes->count()} scope(s).");

        return self::SUCCESS;
    }
}
