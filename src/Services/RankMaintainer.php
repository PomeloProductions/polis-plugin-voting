<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Services;

use Illuminate\Database\Eloquent\Builder;
use Polis\Plugin\Voting\Models\ItemRanking;

/**
 * Persists item placement INCREMENTALLY on {@see ItemRanking} rows, so the read
 * path reads a stored ordinal instead of re-sorting the whole scope every time.
 *
 * Ordering key (strict, unique): `aggregate_score DESC, total_comparisons DESC,
 * votable_id ASC`. Each row stores a dense 1..N ordinal (NOT a competition-tie
 * rank) in two scopes:
 *   - `global_rank` — scope = owner (owner_type + owner_id) + voting_type.
 *   - `list_rank`   — scope = owner + voting_type + list_id (only rows whose
 *                     list_id is set participate; null-list rows have no list
 *                     scope, so their list_rank stays null).
 *
 * The incremental contract: when exactly one row's score changes, that row moves
 * from its stored ordinal R_old to its recomputed ordinal R_new, and ONLY the
 * contiguous band between them is renumbered by ±1 — every row outside the band
 * keeps its exact prior ordinal. Chained per changed item (a single vote changes
 * two: winner up, loser down), this reproduces a full re-sort without performing
 * one. {@see backfill()} does the one-shot full pass for migration / drift
 * repair.
 */
final class RankMaintainer
{
    /**
     * Place a freshly created ranking row at its correct ordinal in each scope it
     * belongs to. The row must already exist (persisted) with null ranks; other
     * rows in the scope must already be a consistent dense ordering. Called once,
     * on creation, so the scope grows while staying consistent.
     */
    public function insertOnCreate(ItemRanking $row): void
    {
        $this->insertIntoScope($row, 'global_rank', $this->globalScope($row));

        if ($row->list_id !== null) {
            $this->insertIntoScope($row, 'list_rank', $this->listScope($row));
        }

        $row->save();
    }

    /**
     * After a row's tallies/score changed, move it to its new ordinal in each
     * scope via a contiguous band shift. Assumes every OTHER row in the scope is
     * currently a consistent dense ordering (true when maintained from creation),
     * so only the band between old and new positions is touched.
     */
    public function applyMove(ItemRanking $row): void
    {
        $this->moveWithinScope($row, 'global_rank', $this->globalScope($row));

        if ($row->list_id !== null) {
            $this->moveWithinScope($row, 'list_rank', $this->listScope($row));
        }

        $row->save();
    }

    /**
     * Full ordered pass: recompute a dense strict 1..N ordinal for EVERY row in
     * the owner + voting_type scope (global_rank) and within each list (list_rank)
     * from the current scores. Used to migrate existing data / first-enable the
     * feature, and to repair drift from the incremental path (the reconciliation
     * job). One ordered read; reuses {@see RankAssigner::assignSequential()}.
     */
    public function backfill(string $ownerType, int $ownerId, string $votingType): void
    {
        /** @var array<int, ItemRanking> $rows */
        $rows = ItemRanking::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('voting_type', $votingType)
            ->orderByDesc('aggregate_score')
            ->orderByDesc('total_comparisons')
            ->orderBy('votable_id')
            ->get()
            ->all();

        if ($rows === []) {
            return;
        }

        $globalRanks = RankAssigner::assignSequential($rows);

        // Rows arrive globally ordered, so a per-list slice is already in the
        // correct order for its own dense 1..N ordinal.
        $byList = [];
        foreach ($rows as $row) {
            if ($row->list_id !== null) {
                $byList[$row->list_id][] = $row;
            }
        }

        $listRanks = [];
        foreach ($byList as $listRows) {
            $listRanks += RankAssigner::assignSequential($listRows);
        }

        foreach ($rows as $row) {
            $row->global_rank = $globalRanks[$row->id];
            $row->list_rank = $row->list_id !== null ? ($listRanks[$row->id] ?? null) : null;
            $row->save();
        }
    }

    // -----------------------------------------------------------------
    // Scope-level primitives
    // -----------------------------------------------------------------

    /**
     * Insert $row at its computed ordinal within a scope: shift every row already
     * at or below that ordinal down by one, then set the row (in memory — the
     * caller saves). No-ops safely when the scope is empty (ordinal 1, nothing to
     * shift).
     *
     * @param  array<string, mixed>  $scope
     */
    private function insertIntoScope(ItemRanking $row, string $column, array $scope): void
    {
        $new = $this->computeOrdinal($row, $scope);

        $this->scopeQuery($scope)
            ->where('id', '!=', $row->id)
            ->where($column, '>=', $new)
            ->increment($column);

        $row->{$column} = $new;
    }

    /**
     * Move $row from its stored ordinal to its recomputed ordinal, renumbering
     * only the contiguous band between them (±1). A null stored ordinal is an
     * insert. Sets the row in memory; the caller saves.
     *
     * @param  array<string, mixed>  $scope
     */
    private function moveWithinScope(ItemRanking $row, string $column, array $scope): void
    {
        $old = $row->{$column};

        if ($old === null) {
            $this->insertIntoScope($row, $column, $scope);

            return;
        }

        $new = $this->computeOrdinal($row, $scope);

        if ($new === $old) {
            return;
        }

        if ($new < $old) {
            // Moved UP: the rows that were in [new, old-1] slide down by one.
            $this->scopeQuery($scope)
                ->where('id', '!=', $row->id)
                ->whereBetween($column, [$new, $old - 1])
                ->increment($column);
        } else {
            // Moved DOWN: the rows that were in [old+1, new] slide up by one.
            $this->scopeQuery($scope)
                ->where('id', '!=', $row->id)
                ->whereBetween($column, [$old + 1, $new])
                ->decrement($column);
        }

        $row->{$column} = $new;
    }

    /**
     * The row's 1-based ordinal computed purely from scores (never from stored
     * ranks): 1 + the number of OTHER rows in the scope that sort strictly before
     * it under `aggregate_score DESC, total_comparisons DESC, votable_id ASC`.
     *
     * @param  array<string, mixed>  $scope
     */
    private function computeOrdinal(ItemRanking $row, array $scope): int
    {
        $before = $this->scopeQuery($scope)
            ->where('id', '!=', $row->id)
            ->where(function (Builder $q) use ($row): void {
                $q->where('aggregate_score', '>', $row->aggregate_score)
                    ->orWhere(function (Builder $q) use ($row): void {
                        $q->where('aggregate_score', $row->aggregate_score)
                            ->where('total_comparisons', '>', $row->total_comparisons);
                    })
                    ->orWhere(function (Builder $q) use ($row): void {
                        $q->where('aggregate_score', $row->aggregate_score)
                            ->where('total_comparisons', $row->total_comparisons)
                            ->where('votable_id', '<', $row->votable_id);
                    });
            })
            ->count();

        return $before + 1;
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    private function scopeQuery(array $scope): Builder
    {
        return ItemRanking::query()->where($scope);
    }

    /**
     * @return array<string, mixed>
     */
    private function globalScope(ItemRanking $row): array
    {
        return [
            'owner_type' => $row->owner_type,
            'owner_id' => $row->owner_id,
            'voting_type' => $row->voting_type,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listScope(ItemRanking $row): array
    {
        return [
            'owner_type' => $row->owner_type,
            'owner_id' => $row->owner_id,
            'voting_type' => $row->voting_type,
            'list_id' => $row->list_id,
        ];
    }
}
