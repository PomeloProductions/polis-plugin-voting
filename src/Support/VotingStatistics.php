<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Support;

use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\VotingPlugin;
use Polis\Plugin\Voting\VotingPluginServiceProvider;
use Polis\Plugins\PluginRegistrar;
use Polis\Services\Statistic\MultiDimensionalAggregationService;

/**
 * Declares the plugin's voting tallies as polis-laravel multi-dimensional
 * Statistic specs (Phase 4).
 *
 * The specs are handed to {@see PluginRegistrar::statistics()} in
 * {@see VotingPlugin::register()} and seeded (idempotently)
 * into the host app's `statistics` table by the plugin manager. Computation then
 * runs through the generic GROUP BY engine
 * ({@see MultiDimensionalAggregationService}) rather
 * than the bespoke `item_rankings` columns — those remain as a fast per-item
 * cache; these Statistics are the generic, consumer-dimensionable source.
 *
 * Shape
 * -----
 * Base table = `ballot_items` (one row per compared votable, carrying `score`).
 * Join path: ballot_items → ballots (ballot_id) → voting_sessions
 * (voting_session_id). Keying:
 *   - target     = the session OWNER (voting_sessions.owner_id), a joined-column
 *                  primary-target binding with the owner's morph alias as the
 *                  literal type (see config `plugin.voting.defaults.statistics.owner_type`);
 *   - dimensions = the votable (ballot_items.votable_type/votable_id — an entity
 *                  axis resolved per-row from the type column) + the voting_type
 *                  (voting_sessions.voting_type — a scalar axis);
 *   - filter     = only DECIDED ballots (ballots.status = 'decided'), a plain
 *                  `=` filter on the joined status column.
 *
 * The three stats:
 *   1. voting.ballots_completed — COUNT of ballot_items in decided ballots =
 *      decided participation per votable. The win-rate DENOMINATOR.
 *   2. voting.ballots_score — SUM of ballot_item.score. The win-rate NUMERATOR.
 *   3. voting.win_rate — derived ratio(score, completed) = average score
 *      (= wins/total for binary head-to-head).
 */
final class VotingStatistics
{
    /**
     * Morph alias for the statistic base table (`ballot_items`). Registered in
     * the morph map by {@see VotingPluginServiceProvider}
     * so the engine can resolve the base table from the spec's `model` key.
     */
    public const MODEL_ALIAS = 'voting_ballot_item';

    public const STAT_COMPLETED = 'voting.ballots_completed';

    public const STAT_SCORE = 'voting.ballots_score';

    public const STAT_WIN_RATE = 'voting.win_rate';

    /**
     * The three statistic specs, in seed order (base stats first so the derived
     * spec's operand NAMES resolve to seeded ids).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function specs(): array
    {
        $ballots = VotingTables::ballots();
        $sessions = VotingTables::sessions();

        // ballot_items (base) → ballots (b) → voting_sessions (vs). Both joins
        // guard soft-deletes by default, so an undone (soft-deleted) ballot or a
        // soft-deleted session is excluded from the tallies automatically.
        $joins = [
            [
                'table' => $ballots,
                'alias' => 'b',
                'left' => 'base.ballot_id',
                'right' => 'b.id',
            ],
            [
                'table' => $sessions,
                'alias' => 'vs',
                'left' => 'b.voting_session_id',
                'right' => 'vs.id',
            ],
        ];

        // votable = the entity being voted on (polymorphic, type resolved per
        // row from votable_type); voting_type = the consumer category (scalar on
        // the joined session row).
        $dimensions = [
            [
                'name' => 'votable',
                'kind' => 'entity',
                'id_column' => 'votable_id',
                'type_column' => 'votable_type',
            ],
            [
                'name' => 'voting_type',
                'kind' => 'scalar',
                'column' => 'vs.voting_type',
            ],
        ];

        // Primary-axis (target) binding: the session owner on the joined session
        // table. The engine carries a literal morph alias for the target type.
        $target = [
            'type' => self::ownerType(),
            'id_column' => 'vs.owner_id',
        ];

        // Only DECIDED ballots carry item scores; a plain `=` on the explicit
        // status column (no IS NULL gymnastics).
        $decidedFilter = [
            [
                'field' => 'b.status',
                'operator' => '=',
                'value' => Ballot::STATUS_DECIDED,
            ],
        ];

        return [
            // Denominator: decided participation count per votable.
            [
                'name' => self::STAT_COMPLETED,
                'kind' => 'count',
                'model' => self::MODEL_ALIAS,
                'relation' => '',
                'dimensions' => $dimensions,
                'joins' => $joins,
                'measure' => [
                    'aggregate' => 'count',
                    'target' => $target,
                ],
                'filters' => $decidedFilter,
                'public' => true,
            ],
            // Numerator: SUM of ballot_item.score per votable.
            [
                'name' => self::STAT_SCORE,
                'kind' => 'count',
                'model' => self::MODEL_ALIAS,
                'relation' => '',
                'dimensions' => $dimensions,
                'joins' => $joins,
                'measure' => [
                    'aggregate' => 'sum',
                    'column' => 'score',
                    'target' => $target,
                ],
                'filters' => $decidedFilter,
                'public' => true,
            ],
            // Derived average score: ratio(score, completed). For binary
            // head-to-head this equals wins / total.
            [
                'name' => self::STAT_WIN_RATE,
                'kind' => 'derived',
                'derived_definition' => [
                    'operation' => 'ratio',
                    'operands' => [self::STAT_SCORE, self::STAT_COMPLETED],
                ],
                'public' => true,
            ],
        ];
    }

    /**
     * The morph alias of the session owner entity used as the statistics target
     * type. Resolved defensively (the specs may be built before the plugin's own
     * namespaced config defaults are merged), falling back to `user`.
     */
    public static function ownerType(): string
    {
        if (function_exists('config')) {
            $ownerType = config('plugin.voting.defaults.statistics.owner_type');
            if (is_string($ownerType) && $ownerType !== '') {
                return $ownerType;
            }
        }

        return 'user';
    }
}
