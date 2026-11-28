<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Polis\Plugin\Voting\Services\RankMaintainer;

/**
 * Full-recomputes an owner's persisted item ranks for one voting_type, repairing
 * any drift the incremental per-vote shift may have accumulated.
 *
 * {@see ShouldBeUnique} per (owner_type, owner_id, voting_type): a burst of votes
 * enqueues one reconciliation, not one per vote. Dispatch it debounced via
 * {@see dispatchDebounced()} (a short delay + the uniqueness lock), so the single
 * recompute runs once the burst settles. Runs on its own queue (configurable via
 * `plugin.voting.defaults.rankings.reconcile_queue`) so a sweep never blocks the
 * latency-sensitive default queue.
 */
final class ReconcileItemRankingsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * How long (seconds) the uniqueness lock is held, bounding a stuck job so a
     * later reconciliation is never permanently blocked.
     */
    public int $uniqueFor = 600;

    public function __construct(
        public readonly string $ownerType,
        public readonly int $ownerId,
        public readonly string $votingType,
    ) {
        $this->onQueue($this->resolveQueue());
    }

    /**
     * Dispatch debounced: delayed by the configured window so a run of votes for
     * the same (owner, voting_type) collapses into one recompute once settled.
     */
    public static function dispatchDebounced(string $ownerType, int $ownerId, string $votingType): void
    {
        self::dispatch($ownerType, $ownerId, $votingType)
            ->delay(now()->addSeconds(self::resolveDelay()));
    }

    public function uniqueId(): string
    {
        return $this->ownerType.'|'.$this->ownerId.'|'.$this->votingType;
    }

    public function handle(RankMaintainer $maintainer): void
    {
        $maintainer->backfill($this->ownerType, $this->ownerId, $this->votingType);
    }

    private function resolveQueue(): string
    {
        $queue = function_exists('config')
            ? config('plugin.voting.defaults.rankings.reconcile_queue', 'voting-rankings')
            : 'voting-rankings';

        return is_string($queue) && $queue !== '' ? $queue : 'voting-rankings';
    }

    private static function resolveDelay(): int
    {
        $delay = function_exists('config')
            ? config('plugin.voting.defaults.rankings.reconcile_delay', 5)
            : 5;

        return is_numeric($delay) ? max(0, (int) $delay) : 5;
    }
}
