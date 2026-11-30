<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Integration;

use App\Models\Candidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Polis\Plugin\Voting\Contracts\BallotCreationStrategy;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Services\DefaultBallotCreationStrategy;
use Polis\Plugin\Voting\Services\HeadToHeadVotingService;
use Polis\Plugin\Voting\Support\VotableItem;
use Polis\Plugin\Voting\Tests\Application\ApplicationTestCase;

/**
 * Proves ballot creation is a bindable seam: the engine, when built by the
 * container, defers WHICH votables to present to whatever
 * {@see BallotCreationStrategy} is bound — the consumer's override wins, and the
 * shipped {@see DefaultBallotCreationStrategy} is the fallback.
 */
final class BallotCreationStrategyTest extends ApplicationTestCase
{
    use RefreshDatabase;

    /**
     * @return array<int, VotableItem>
     */
    private function candidates(int $count): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $c = Candidate::create(['title' => "Item {$i}"]);
            $items[] = new VotableItem(Candidate::class, $c->id);
        }

        return $items;
    }

    public function test_a_container_bound_strategy_drives_the_engines_next_ballot(): void
    {
        [$a, $b, $c] = $this->candidates(3);

        // A strategy that always offers a FIXED pair (a, b), regardless of the
        // smart weighting the default would apply.
        $fixed = new class($a, $b) implements BallotCreationStrategy
        {
            public function __construct(private VotableItem $a, private VotableItem $b) {}

            public function nextBallot(VotingSession $session): ?array
            {
                return [$this->a, $this->b];
            }
        };

        $this->app->instance(BallotCreationStrategy::class, $fixed);

        // Engine resolved through the container picks up the bound strategy.
        $engine = $this->app->make(HeadToHeadVotingService::class);
        $session = $engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, [$c, $a, $b], ['list_id' => 1]);

        $pair = $engine->nextComparison($session);

        $this->assertNotNull($pair);
        $this->assertTrue($pair[0]->equals($a));
        $this->assertTrue($pair[1]->equals($b));
    }

    public function test_the_default_strategy_is_used_when_nothing_is_bound(): void
    {
        $this->assertInstanceOf(
            DefaultBallotCreationStrategy::class,
            $this->app->make(BallotCreationStrategy::class),
        );

        // And it reproduces the prior next-comparison behavior: a real, eligible,
        // uncompared pair drawn from the session pool.
        $items = $this->candidates(3);
        $engine = $this->app->make(HeadToHeadVotingService::class);
        $session = $engine->startSession('user', 1, VotingMethod::HEAD_TO_HEAD, $items, ['list_id' => 1]);

        $pair = $engine->nextComparison($session);

        $this->assertNotNull($pair);
        $this->assertFalse($pair[0]->equals($pair[1]));
        $handles = array_map(static fn (VotableItem $i): string => $i->handle(), $items);
        $this->assertContains($pair[0]->handle(), $handles);
        $this->assertContains($pair[1]->handle(), $handles);
    }
}
