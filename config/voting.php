<?php

declare(strict_types=1);

use Polis\Plugin\Voting\Services\GroupProgressCalculator;
use Polis\Plugin\Voting\Services\PlacementConfidenceCalculator;
use Polis\Plugin\Voting\Services\ScoreProximityWeighting;

/*
|--------------------------------------------------------------------------
| Voting plugin defaults
|--------------------------------------------------------------------------
|
| Merged under config('plugin.voting.defaults.*') by the plugin manager. A
| consumer can override any value from its own config/plugin/voting.php without
| touching the package. Every value here is a tunable of the generic engine —
| there is no domain (game / platform / year) vocabulary anywhere.
|
*/

return [
    // The engine column prefix. Tables ship as `voting_sessions`, `ballots`,
    // `ballot_items`, `item_rankings`. If a consumer app already owns one of
    // these table names, set a prefix (e.g. "polis_") to namespace the plugin's
    // own tables and avoid a collision.
    'table_prefix' => '',

    // Statistic-engine integration (Phase 4). The plugin declares its voting
    // tallies as polis-laravel Statistics via PluginRegistrar::statistics(), so
    // they are computed by the generic statistic engine (and become
    // consumer-dimensionable) instead of living only in the item_rankings cache.
    'statistics' => [
        // The morph alias of the session OWNER entity. The three voting
        // statistics are keyed (target) on voting_sessions.owner_id, and the
        // engine's primary-target binding carries a LITERAL morph alias (it has
        // no per-row type_column for the target), so a consumer whose voting
        // sessions are owned by something other than a `user` sets the alias of
        // that entity here. Read when the specs are built, so a value set in the
        // consumer's own config file is honoured.
        'owner_type' => 'user',
    ],

    // Smart pair-selection weighting knobs. Defaults mirror the engine the
    // plugin was extracted from; see ScoreProximityWeighting for the math.
    'selection' => [
        // Score differences at/above this fraction are treated uniformly.
        'score_diff_cap' => ScoreProximityWeighting::DIFF_CAP,
        // Consecutive wins before the smart-selection focus rotates.
        'focus_rotation_wins' => 5,
    ],

    // Incremental ranking maintenance. Item placement is persisted on
    // item_rankings (global_rank + list_rank) and shifted incrementally per vote;
    // the reconciliation job full-recomputes an owner's ranks to repair any drift.
    'rankings' => [
        // The dedicated queue the reconciliation job runs on, so a batch of
        // recomputes never blocks the latency-sensitive default queue.
        'reconcile_queue' => 'voting-rankings',
        // Debounce delay (seconds) before a dispatched reconciliation runs. Paired
        // with the job's per-(owner, voting_type) uniqueness, a burst of votes
        // collapses into a single recompute.
        'reconcile_delay' => 5,
    ],

    // Placement-confidence thresholds (ranking-level completeness signal).
    'confidence' => [
        'stability_change_threshold' => PlacementConfidenceCalculator::STABILITY_CHANGE_THRESHOLD,
        'stability_target_streak' => PlacementConfidenceCalculator::STABILITY_TARGET_STREAK,
    ],

    // Group-progress / locking thresholds (per-list convergence signal).
    'progress' => [
        'required_stable_placements' => GroupProgressCalculator::REQUIRED_STABLE_PLACEMENTS,
        'absolute_minimum_votes' => GroupProgressCalculator::ABSOLUTE_MINIMUM_VOTES,
        'absolute_maximum_votes' => GroupProgressCalculator::ABSOLUTE_MAXIMUM_VOTES,
    ],
];
