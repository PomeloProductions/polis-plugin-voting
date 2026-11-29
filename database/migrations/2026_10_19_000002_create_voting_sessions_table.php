<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * A single voting pass — the GENERIC core only.
 *
 * The plugin provides the raw voting data; it does not interpret it. A session is
 * therefore just: an owner, the list being voted on, the voting METHOD (how ballots
 * are shown / answered), lifecycle status, and two plain behavioral flags.
 *
 *  - `list_id`       the list being voted on. This is ALSO the ranking ledger key:
 *                    rankings aggregate per (owner, list_id). A consumer that wants
 *                    two independent rankings over overlapping items uses two lists.
 *  - `voting_method` {@see VotingMethod} — head_to_head / ranked_choice / multiple_choice.
 *  - `is_ephemeral`  don't persist rankings beyond the session (a throwaway poll).
 *  - `allow_same_list` whether the ballot strategy may pair items from the same list.
 *
 * Everything the old table carried about HOW a consumer selects ballots or places
 * items (focus, groups, champions, find-the-best, winner streaks, score deltas) is a
 * CONSUMER concern and lives in the consumer's own state, not here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(VotingTables::sessions(), function (Blueprint $table): void {
            $table->id();

            // Polymorphic owner.
            $table->unsignedBigInteger('owner_id');
            $table->string('owner_type');

            // The list being voted on — also the ranking ledger key.
            $table->unsignedBigInteger('list_id')->nullable();

            // How ballots are displayed and answered.
            $table->string('voting_method', 32)->default(VotingMethod::HEAD_TO_HEAD->value);

            // Lifecycle.
            $table->enum('status', ['active', 'completed', 'cancelled'])->default('active');

            // Plain behavioral flags (the only switches the engine itself honors).
            $table->boolean('is_ephemeral')->nullable();
            $table->boolean('allow_same_list')->nullable();

            // Generic tally of ballots cast in this session.
            $table->integer('comparisons_made')->default(0);

            // The candidate pool, pinned as a JSON list of votable handles
            // (`[{type, id, list_id}, ...]`) so ballot selection is deterministic
            // and independent of the host's data source. The engine never looks
            // past these three fields; the consumer owns everything else.
            $table->json('items')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['owner_type', 'owner_id', 'list_id'], 'voting_sessions_owner_list_idx');
            $table->index(['owner_type', 'owner_id', 'status'], 'voting_sessions_owner_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(VotingTables::sessions());
    }
};
