<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Support\VotingTables;

/**
 * A single voting pass for one owner — the GENERIC core only. Entity-agnostic.
 *
 * The plugin provides raw voting data and does not interpret it, so a session is
 * just: an owner, the `list_id` being voted on (also the ranking ledger key), the
 * `voting_method` (how ballots are shown / answered), status, and two plain flags
 * (`is_ephemeral`, `allow_same_list`). How ballots are selected and how results are
 * interpreted (focus, groups, champions, find-the-best, …) are CONSUMER concerns and
 * live in the consumer's own state.
 *
 * @property int $id
 * @property int $owner_id
 * @property string $owner_type
 * @property int|null $list_id
 * @property string $voting_method
 * @property string $status
 * @property bool|null $is_ephemeral
 * @property bool|null $allow_same_list
 * @property int $comparisons_made
 * @property array<int, array{type: string, id: int, list_id: int|null}>|null $items
 * @property-read VotingMethod $method accessor over voting_method (defaults to head-to-head)
 */
class VotingSession extends Model
{
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = ['id'];

    protected $casts = [
        'list_id' => 'integer',
        'is_ephemeral' => 'boolean',
        'allow_same_list' => 'boolean',
        'comparisons_made' => 'integer',
        'items' => 'array',
    ];

    public function getTable(): string
    {
        return VotingTables::sessions();
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * The voting method as its enum, defaulting to head-to-head for legacy rows.
     */
    protected function method(): Attribute
    {
        return Attribute::make(
            get: fn (): VotingMethod => VotingMethod::tryFrom((string) $this->voting_method)
                ?? VotingMethod::HEAD_TO_HEAD,
        );
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function ballots(): HasMany
    {
        return $this->hasMany(Ballot::class, 'voting_session_id');
    }
}
