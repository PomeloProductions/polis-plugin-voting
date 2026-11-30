<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Unit\Support;

use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Support\VotingStatistics;
use Polis\Plugin\Voting\Support\VotingTables;
use Polis\Plugin\Voting\Tests\TestCase;

/**
 * Proves the Phase-4 statistic specs are shaped exactly as the polis-laravel
 * statistic engine consumes them: two base `count` stats (count + sum) over the
 * ballot_items base table joined to ballots → voting_sessions, keyed on the
 * session owner (target), dimensioned by the votable + ledger (list_id) and filtered
 * to decided ballots; plus a derived win-rate ratio whose operands reference the
 * two base stats BY NAME.
 */
final class VotingStatisticsTest extends TestCase
{
    public function test_declares_three_specs_in_seed_order(): void
    {
        $specs = VotingStatistics::specs();

        $this->assertCount(3, $specs);
        $this->assertSame(VotingStatistics::STAT_COMPLETED, $specs[0]['name']);
        $this->assertSame(VotingStatistics::STAT_SCORE, $specs[1]['name']);
        $this->assertSame(VotingStatistics::STAT_WIN_RATE, $specs[2]['name']);

        // Base stats first so the derived operand NAMES can resolve to seeded ids.
        $this->assertSame('count', $specs[0]['kind']);
        $this->assertSame('count', $specs[1]['kind']);
        $this->assertSame('derived', $specs[2]['kind']);
    }

    public function test_base_stats_count_the_ballot_items_table_via_declarative_joins(): void
    {
        [$completed, $score] = VotingStatistics::specs();

        foreach ([$completed, $score] as $spec) {
            // Base table resolves from the ballot_items morph alias.
            $this->assertSame(VotingStatistics::MODEL_ALIAS, $spec['model']);

            // ballot_items → ballots (b) → voting_sessions (vs), honouring prefix.
            $this->assertSame([
                [
                    'table' => VotingTables::ballots(),
                    'alias' => 'b',
                    'left' => 'base.ballot_id',
                    'right' => 'b.id',
                ],
                [
                    'table' => VotingTables::sessions(),
                    'alias' => 'vs',
                    'left' => 'b.voting_session_id',
                    'right' => 'vs.id',
                ],
            ], $spec['joins']);

            // Target = the session owner on the joined voting_sessions table.
            $this->assertSame(
                ['type' => 'user', 'id_column' => 'vs.owner_id'],
                $spec['measure']['target'],
            );

            // Dimensions = the polymorphic votable (type resolved per row) +
            // the scalar ledger (list_id) on the joined session row.
            $this->assertSame([
                [
                    'name' => 'votable',
                    'kind' => 'entity',
                    'id_column' => 'votable_id',
                    'type_column' => 'votable_type',
                ],
                [
                    'name' => 'list_id',
                    'kind' => 'scalar',
                    'column' => 'vs.list_id',
                ],
            ], $spec['dimensions']);

            // Only DECIDED ballots, a plain `=` filter on the joined status col.
            $this->assertSame([
                ['field' => 'b.status', 'operator' => '=', 'value' => Ballot::STATUS_DECIDED],
            ], $spec['filters']);
        }
    }

    public function test_completed_counts_and_score_sums(): void
    {
        [$completed, $score] = VotingStatistics::specs();

        // Denominator: COUNT of ballot_items in decided ballots.
        $this->assertSame('count', $completed['measure']['aggregate']);
        $this->assertArrayNotHasKey('column', $completed['measure']);

        // Numerator: SUM of ballot_item.score.
        $this->assertSame('sum', $score['measure']['aggregate']);
        $this->assertSame('score', $score['measure']['column']);
    }

    public function test_win_rate_is_a_ratio_of_score_over_completed_by_name(): void
    {
        $winRate = VotingStatistics::specs()[2];

        $this->assertSame('ratio', $winRate['derived_definition']['operation']);
        // Numerator THEN denominator: score / completed = average score.
        $this->assertSame(
            [VotingStatistics::STAT_SCORE, VotingStatistics::STAT_COMPLETED],
            $winRate['derived_definition']['operands'],
        );
    }

    public function test_owner_type_follows_config_with_a_user_default(): void
    {
        $this->assertSame('user', VotingStatistics::ownerType());

        config()->set('plugin.voting.defaults.statistics.owner_type', 'organization');
        $this->assertSame('organization', VotingStatistics::ownerType());
        $this->assertSame(
            ['type' => 'organization', 'id_column' => 'vs.owner_id'],
            VotingStatistics::specs()[0]['measure']['target'],
        );
    }
}
