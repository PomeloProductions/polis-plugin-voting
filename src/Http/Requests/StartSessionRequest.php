<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Polis\Plugin\Voting\Enums\VotingMethod;

/**
 * Validates a start-session request.
 *
 * `voting_method` is OPTIONAL and defaults to head_to_head; it governs ONLY how a
 * ballot is displayed and answered (the plugin's single "type" concept). The
 * ledger is the `options.list_id` (or derived from the items). Behavior is driven
 * by the `ephemeral` / `allow_same_list` options.
 */
class StartSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'voting_method' => ['sometimes', 'string', Rule::enum(VotingMethod::class)],

            'items' => ['required', 'array', 'min:2'],
            'items.*.type' => ['required', 'string', 'max:255'],
            'items.*.id' => ['required', 'integer'],
            'items.*.list_id' => ['nullable', 'integer'],

            'options' => ['sometimes', 'array'],
            'options.ephemeral' => ['sometimes', 'boolean'],
            'options.allow_same_list' => ['sometimes', 'boolean'],
            'options.list_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
