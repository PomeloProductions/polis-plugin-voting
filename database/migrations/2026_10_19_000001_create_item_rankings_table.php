<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * Per-owner ranking of a votable item within a LEDGER scope.
 *
 * The plugin provides the raw voting data; a ranking row is the aggregate tally
 * of one votable for one owner within one ledger. The ledger is the generic
 * `list_id` — the SAME key the session carries — so rankings aggregate per
 * `(owner_type, owner_id, list_id)`. A consumer that wants two independent
 * rankings over overlapping items uses two lists.
 *
 * Entity-agnostic: both the owner and the votable are polymorphic. The engine
 * stores only ids, types, tallies and the derived `aggregate_score`, plus the
 * dense `global_rank` ordinal it persists for the scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(VotingTables::itemRankings(), function (Blueprint $table): void {
            $table->id();

            // Polymorphic owner (the entity whose personal ranking this is).
            $table->unsignedBigInteger('owner_id');
            $table->string('owner_type');

            // Polymorphic votable item being ranked.
            $table->unsignedBigInteger('votable_id');
            $table->string('votable_type');

            // The ledger this ranking belongs to — the scope key (owner + list_id).
            // Nullable: a session with no explicit list ranks in the owner's
            // default (null) ledger.
            $table->unsignedBigInteger('list_id')->nullable();

            // Head-to-head tallies + derived score.
            $table->integer('wins')->default(0);
            $table->integer('total_comparisons')->default(0);
            $table->decimal('aggregate_score', 10, 9)->default(0);

            // Dense 1..N ordinal within the (owner, list_id) scope (nullable until
            // computed).
            $table->integer('global_rank')->nullable();

            // Generic activity timestamps.
            $table->dateTime('first_compared_at')->nullable();
            $table->dateTime('last_compared_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // One ranking row per owner + item + ledger.
            $table->unique(
                ['owner_type', 'owner_id', 'votable_type', 'votable_id', 'list_id'],
                'item_rankings_owner_item_list_unique'
            );
            $table->index(['owner_type', 'owner_id', 'list_id'], 'item_rankings_owner_list_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(VotingTables::itemRankings());
    }
};
