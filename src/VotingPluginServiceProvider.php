<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Polis\Plugin\Voting\Console\BackfillItemRanksCommand;
use Polis\Plugin\Voting\Contracts\BallotCreationStrategy;
use Polis\Plugin\Voting\Contracts\RankingRecalculator;
use Polis\Plugin\Voting\Contracts\VotingEngineContract;
use Polis\Plugin\Voting\Models\BallotItem;
use Polis\Plugin\Voting\Services\DefaultBallotCreationStrategy;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Services\RecalculateItemRankings;
use Polis\Plugin\Voting\Support\VotingStatistics;

/**
 * Package service provider for the Voting plugin.
 *
 * Auto-registered via composer's `extra.laravel.providers`, so requiring the
 * package activates it. Its responsibilities are intentionally narrow: expose
 * the package's default config for publishing and provide a FALLBACK binding
 * for the engine so the service resolves even in a consumer that uses the
 * engine directly without listing the plugin in `config('plugins.enabled')`.
 *
 * The canonical activation path — routes, migrations, the override-aware engine
 * binding, and namespaced plugin config — flows through {@see VotingPlugin}'s
 * {@see VotingPlugin::register()} applied by the polis-laravel PluginManager
 * when a consumer enables the plugin. This provider does not duplicate that
 * application; it only guarantees the engine is resolvable and the config
 * publishable.
 */
final class VotingPluginServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom($this->configPath(), 'plugin.voting.defaults');

        // Fallback bindings. The plugin's register() installs override-aware
        // bindings (consumer App\... wins); these ensure the contracts always
        // resolve even without the plugin enabled.
        if (! $this->app->bound(VotingEngineContract::class)) {
            $this->app->bind(VotingEngineContract::class, HeadToHeadVotingService::class);
        }

        if (! $this->app->bound(BallotCreationStrategy::class)) {
            $this->app->bind(BallotCreationStrategy::class, DefaultBallotCreationStrategy::class);
        }

        if (! $this->app->bound(RankingRecalculator::class)) {
            $this->app->bind(RankingRecalculator::class, RecalculateItemRankings::class);
        }
    }

    public function boot(): void
    {
        // Map the statistic base table (`ballot_items`) to its morph alias so the
        // polis-laravel statistic engine can resolve the base table from the
        // Phase-4 Statistic specs' `model` key. Merged (the default), so it never
        // clobbers a consumer's own morph map.
        Relation::morphMap([
            VotingStatistics::MODEL_ALIAS => BallotItem::class,
        ]);

        if ($this->app->runningInConsole()) {
            $this->publishes([
                $this->configPath() => $this->app->configPath('plugin/voting.php'),
            ], 'polis-plugin-voting-config');

            $this->commands([
                BackfillItemRanksCommand::class,
            ]);
        }
    }

    private function configPath(): string
    {
        return dirname(__DIR__).'/config/voting.php';
    }
}
