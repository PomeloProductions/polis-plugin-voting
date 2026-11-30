<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Console;

use Illuminate\Console\Command;
use Polis\Plugin\Voting\Contracts\RankingRecalculator;
use Polis\Plugin\Voting\Models\ItemRanking;

/**
 * Rebuilds persisted item rankings (tallies + global_rank) across existing
 * {@see ItemRanking} data by one full recompute per owner + ledger (`list_id`).
 *
 * Use it when migrating data created before the current ranking path, or when
 * first enabling the feature. With --owner-type/--owner-id/--list-id it rebuilds
 * a single scope; with none it sweeps every distinct (owner_type, owner_id,
 * list_id) tuple that has ranking rows.
 */
final class BackfillItemRanksCommand extends Command
{
    protected $signature = 'voting:backfill-ranks
        {--owner-type= : Restrict to this owner morph type}
        {--owner-id= : Restrict to this owner id}
        {--list-id= : Restrict to this ledger (list_id)}';

    protected $description = 'Rebuild persisted item_rankings (tallies + global_rank) from the active ballot ledger.';

    public function handle(RankingRecalculator $recalculator): int
    {
        $ownerType = $this->option('owner-type');
        $ownerId = $this->option('owner-id');
        $listId = $this->option('list-id');

        $scopes = ItemRanking::query()
            ->select('owner_type', 'owner_id', 'list_id')
            ->when($ownerType !== null, fn ($q) => $q->where('owner_type', $ownerType))
            ->when($ownerId !== null, fn ($q) => $q->where('owner_id', (int) $ownerId))
            ->when($listId !== null, fn ($q) => $q->where('list_id', (int) $listId))
            ->distinct()
            ->get();

        foreach ($scopes as $scope) {
            $recalculator->recalculate($scope->owner_type, (int) $scope->owner_id, (int) $scope->list_id);
        }

        $this->info("Rebuilt rankings for {$scopes->count()} scope(s).");

        return self::SUCCESS;
    }
}
