<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * One recorded ballot: a single decision over a SET of polymorphic votables.
 *
 * Generalized from the old one-row-per-comparison model. A head-to-head
 * comparison is the 2-item case (winner score = 1, loser score = 0); a
 * ranked-choice vote is the N-item case (positional score per item). The vote is
 * folded into each {@see BallotItem}'s `score` — there is no winner column on the
 * ballot; the "winner" is the item with the highest score.
 *
 * `pair_key` is the normalised, order-independent dedup handle for the set of
 * votables in this ballot, so a set can be de-duplicated regardless of
 * presentation order. Soft-deleted on revote so an undo can restore the prior
 * decision via `first_shown_votable_*`.
 *
 * @property int $id
 * @property int $voting_session_id
 * @property string $status
 * @property bool $is_auto_resolved
 * @property int|null $group
 * @property string|null $pair_key
 * @property int|null $first_shown_votable_id
 * @property string|null $first_shown_votable_type
 */
class Ballot extends Model
{
    use SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DECIDED = 'decided';

    public const STATUS_SKIPPED = 'skipped';

    protected $guarded = ['id'];

    protected $casts = [
        'is_auto_resolved' => 'boolean',
        'group' => 'integer',
    ];

    public function getTable(): string
    {
        return VotingTables::ballots();
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(VotingSession::class, 'voting_session_id');
    }

    public function ballotItems(): HasMany
    {
        return $this->hasMany(BallotItem::class, 'ballot_id');
    }

    /**
     * The winning ballot item: the one with the highest score, provided that
     * score is positive. Null for a skipped ballot or a ballot with no positive
     * score (e.g. an all-zero / unresolved set).
     */
    public function winner(): ?BallotItem
    {
        /** @var BallotItem|null $top */
        $top = $this->ballotItems()
            ->orderByDesc('score')
            ->orderBy('position')
            ->orderBy('id')
            ->first();

        if ($top === null || (float) $top->score <= 0.0) {
            return null;
        }

        return $top;
    }

    public function isSkipped(): bool
    {
        return $this->status === self::STATUS_SKIPPED;
    }
}
