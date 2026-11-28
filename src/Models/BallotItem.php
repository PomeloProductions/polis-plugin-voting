<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * One votable within a {@see Ballot}, carrying its `score` — THE VOTE.
 *
 * Head-to-head folds the winner/loser distinction into the score (winner = 1,
 * loser = 0); ranked-choice uses a positional score per item. The item is
 * polymorphic — the engine only stores `(votable_type, votable_id)`.
 *
 * @property int $id
 * @property int $ballot_id
 * @property int $votable_id
 * @property string $votable_type
 * @property float $score
 * @property bool $was_first_shown
 * @property int $position
 */
class BallotItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'score' => 'decimal:6',
        'was_first_shown' => 'boolean',
        'position' => 'integer',
    ];

    public function getTable(): string
    {
        return VotingTables::ballotItems();
    }

    public function ballot(): BelongsTo
    {
        return $this->belongsTo(Ballot::class, 'ballot_id');
    }

    public function votable(): MorphTo
    {
        return $this->morphTo();
    }
}
