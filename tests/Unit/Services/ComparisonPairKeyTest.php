<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use Polis\Plugin\Voting\Services\ComparisonPairKey;
use Polis\Plugin\Voting\Support\VotableItem;

final class ComparisonPairKeyTest extends TestCase
{
    public function test_key_is_order_independent(): void
    {
        $this->assertSame('3_7', ComparisonPairKey::for(3, 7));
        $this->assertSame('3_7', ComparisonPairKey::for(7, 3));
    }

    public function test_equal_ids_produce_symmetric_key(): void
    {
        $this->assertSame('5_5', ComparisonPairKey::for(5, 5));
    }

    public function test_votable_pair_key_is_order_independent(): void
    {
        $a = new VotableItem('App\\Models\\Candidate', 3);
        $b = new VotableItem('App\\Models\\Candidate', 7);

        $expected = 'App\\Models\\Candidate#3|App\\Models\\Candidate#7';
        $this->assertSame($expected, ComparisonPairKey::forVotables($a, $b));
        $this->assertSame($expected, ComparisonPairKey::forVotables($b, $a));
    }

    public function test_votable_key_separates_colliding_ids_by_type(): void
    {
        // Same id, different type -> distinct handles, so no collision.
        $a = new VotableItem('TypeA', 5);
        $b = new VotableItem('TypeB', 5);

        $this->assertSame('TypeA#5|TypeB#5', ComparisonPairKey::forVotables($a, $b));
    }

    public function test_pair_key_generalizes_to_n_votables(): void
    {
        $items = [
            new VotableItem('T', 4),
            new VotableItem('T', 1),
            new VotableItem('T', 3),
        ];

        $expected = 'T#1|T#3|T#4';
        $this->assertSame($expected, ComparisonPairKey::forVotables(...$items));
        // Reordering the same set yields the same key.
        $this->assertSame($expected, ComparisonPairKey::forVotables($items[2], $items[0], $items[1]));
    }
}
