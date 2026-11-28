<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a start-session request. `voting_type` is REQUIRED — never defaulted.
 * `system` is an OPTIONAL consumer-defined metadata label (free-form): the engine
 * never branches on it, so there is no fixed set of valid values. Behavior is
 * driven by the `ephemeral` / `allow_same_list` options instead.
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
            'system' => ['sometimes', 'nullable', 'string', 'max:32'],
            'voting_type' => ['required', 'string', 'max:50'],

            'items' => ['required', 'array', 'min:2'],
            'items.*.type' => ['required', 'string', 'max:255'],
            'items.*.id' => ['required', 'integer'],
            'items.*.list_id' => ['nullable', 'integer'],

            'options' => ['sometimes', 'array'],
            'options.ephemeral' => ['sometimes', 'boolean'],
            'options.allow_same_list' => ['sometimes', 'boolean'],
            'options.subset_only' => ['sometimes', 'boolean'],
            'options.is_comprehensive' => ['sometimes', 'boolean'],
            'options.is_revote' => ['sometimes', 'boolean'],
            'options.is_find_the_best' => ['sometimes', 'boolean'],
            'options.win_goal' => ['sometimes', 'integer', 'min:1'],
            'options.list_id' => ['sometimes', 'nullable', 'integer'],
            'options.focus' => ['sometimes', 'array'],
            'options.focus.type' => ['required_with:options.focus', 'string', 'max:255'],
            'options.focus.id' => ['required_with:options.focus', 'integer'],
            'options.focus.list_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
