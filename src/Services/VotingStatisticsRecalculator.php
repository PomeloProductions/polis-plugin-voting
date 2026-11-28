<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Services;

use App\Models\Statistic\Statistic;
use Illuminate\Database\Eloquent\Model;
use Polis\Plugin\Voting\Support\VotingStatistics;
use Polis\Services\Statistic\DerivedStatisticService;
use Polis\Services\Statistic\MultiDimensionalStatisticService;

/**
 * Recomputes the plugin's voting Statistics (Phase 4) for one owner.
 *
 * A straightforward engine recompute: the two base stats
 * ({@see VotingStatistics::STAT_COMPLETED}, {@see VotingStatistics::STAT_SCORE})
 * are recomputed scoped to the owner via the engine's
 * {@see MultiDimensionalStatisticService::recomputeForTarget()}, then the derived
 * win-rate ({@see VotingStatistics::STAT_WIN_RATE}) is recomputed from the fresh
 * operand cells. This is NOT the incremental (tuple-delta) path — that is Phase
 * 5; a full per-owner recompute is sufficient here.
 *
 * The statistic Eloquent model is resolved from `config('plugins.statistics.model')`
 * (the same key the plugin seeder uses), defaulting to the consumer's
 * `App\Models\Statistic\Statistic`, so the recalculator stays host-agnostic.
 */
final class VotingStatisticsRecalculator
{
    public function __construct(
        private readonly MultiDimensionalStatisticService $multiDimensional,
        private readonly DerivedStatisticService $derived,
    ) {}

    /**
     * Recompute the three voting stats for a single owner.
     *
     * @param  string  $ownerType  The owner's morph alias. MUST match the
     *                             configured statistics owner type
     *                             ({@see VotingStatistics::ownerType()}), since the
     *                             engine stamps that literal type on every cell.
     * @param  int|string  $ownerId  The owner's key.
     */
    public function recomputeForOwner(string $ownerType, int|string $ownerId): void
    {
        $model = $this->statisticModel();

        foreach ([VotingStatistics::STAT_COMPLETED, VotingStatistics::STAT_SCORE] as $name) {
            /** @var Statistic|null $statistic */
            $statistic = $model::query()->where('name', $name)->first();

            if ($statistic instanceof Model) {
                $this->multiDimensional->recomputeForTarget($statistic, $ownerType, $ownerId);
            }
        }

        /** @var Statistic|null $winRate */
        $winRate = $model::query()->where('name', VotingStatistics::STAT_WIN_RATE)->first();

        if ($winRate instanceof Model) {
            // Derived cells are produced from the operand cells just written
            // above (sparse: only where operands exist), so the win-rate lands
            // for exactly the (owner, votable, voting_type) cells that have
            // decided participation.
            $this->derived->recompute($winRate);
        }
    }

    /**
     * The Eloquent model class backing the `statistics` table.
     *
     * @return class-string<Model>
     */
    private function statisticModel(): string
    {
        $model = function_exists('config')
            ? config('plugins.statistics.model', 'App\\Models\\Statistic\\Statistic')
            : 'App\\Models\\Statistic\\Statistic';

        /** @var class-string<Model> $model */
        $model = is_string($model) && $model !== '' ? $model : 'App\\Models\\Statistic\\Statistic';

        return $model;
    }
}
