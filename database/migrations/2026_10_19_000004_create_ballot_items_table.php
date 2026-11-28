<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Polis\Plugin\Voting\Models\Ballot;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * One votable within a ballot, carrying its `score` — THE VOTE.
 *
 * Head-to-head folds the winner/loser distinction into the score (winner = 1,
 * loser = 0); ranked-choice uses a positional score for each of the N items.
 * There is no separate winner column: the "winner" is simply the item with the
 * highest score (see {@see Ballot::winner()}).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(VotingTables::ballotItems(), function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('ballot_id');

            $table->unsignedBigInteger('votable_id');
            $table->string('votable_type');

            // THE VOTE. Decimal so ranked-choice / weighted systems can store a
            // positional or fractional score, not just 1/0.
            $table->decimal('score', 10, 6)->default(0);

            $table->boolean('was_first_shown')->default(false);
            $table->unsignedTinyInteger('position')->default(0);

            $table->timestamps();

            $table->index('ballot_id', 'ballot_items_ballot_idx');
            $table->index(['votable_type', 'votable_id'], 'ballot_items_votable_idx');
            $table->index(
                ['ballot_id', 'votable_type', 'votable_id'],
                'ballot_items_ballot_votable_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(VotingTables::ballotItems());
    }
};
