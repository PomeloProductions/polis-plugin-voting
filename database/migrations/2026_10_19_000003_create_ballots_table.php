<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * One recorded ballot: a single decision over a SET of votable items. Generalized
 * from HSC's one-row-per-comparison `voting_comparisons` into a ballot +
 * ballot_items(score) model.
 *
 * A head-to-head comparison is the 2-item case of a ballot; ranked-choice is the
 * N-item case. The vote itself lives per item on `ballot_items.score` — there is
 * no winner column on the ballot. A `decided` ballot carries item scores; a
 * `skipped` ballot carries none.
 *
 * `pair_key` is the normalised, order-independent dedup handle for the SET of
 * votables in this ballot (for 2-item ballots the sorted "type#id|type#id"). It
 * replaces the old (item_a_id, item_b_id) index for the hot "already compared in
 * this session" lookup. Items are polymorphic, so the handles carry the type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(VotingTables::ballots(), function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('voting_session_id');

            // pending | decided | skipped. A decided ballot has item scores; a
            // skipped ballot has none.
            $table->string('status')->default('decided');
            $table->boolean('is_auto_resolved')->default(false);
            $table->unsignedTinyInteger('group')->nullable();

            // Normalised dedup handle for the set of votables in this ballot.
            $table->string('pair_key')->nullable();

            // Which votable was shown first in the UI (for undo restoration).
            $table->unsignedBigInteger('first_shown_votable_id')->nullable();
            $table->string('first_shown_votable_type')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('voting_session_id', 'ballots_session_idx');
            // Covering index for the hottest query (all compared sets in a
            // session), mirroring the HSC performance index. Replaces the old
            // (voting_session_id, deleted_at, item_a_id, item_b_id) index.
            $table->index(
                ['voting_session_id', 'deleted_at', 'pair_key'],
                'ballots_compared_sets_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(VotingTables::ballots());
    }
};
