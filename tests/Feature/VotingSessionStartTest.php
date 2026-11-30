<?php

declare(strict_types=1);

namespace Polis\Plugin\Voting\Tests\Feature;

use App\Models\Candidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Polis\Plugin\Voting\Enums\VotingMethod;
use Polis\Plugin\Voting\Models\VotingSession;
use Polis\Plugin\Voting\Tests\Application\ApplicationTestCase;

/**
 * POST /voting/sessions — start a session. REQUIRED at least two items.
 * `voting_method` is OPTIONAL and defaults to head_to_head.
 */
final class VotingSessionStartTest extends ApplicationTestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        $a = Candidate::create(['title' => 'A']);
        $b = Candidate::create(['title' => 'B']);

        return [
            'voting_method' => VotingMethod::HEAD_TO_HEAD->value,
            'owner_type' => 'user',
            'owner_id' => 1,
            'options' => ['list_id' => 1],
            'items' => [
                ['type' => Candidate::class, 'id' => $a->id],
                ['type' => Candidate::class, 'id' => $b->id],
            ],
        ];
    }

    public function test_starts_a_session_successfully(): void
    {
        $response = $this->postJson('voting/sessions', $this->validPayload());

        $response->assertCreated()
            ->assertJsonStructure(['session' => ['id', 'voting_method', 'list_id'], 'next_comparison', 'progress']);

        $this->assertDatabaseHas((new VotingSession)->getTable(), [
            'voting_method' => 'head_to_head',
            'list_id' => 1,
        ]);
    }

    public function test_voting_method_is_optional_and_defaults_to_head_to_head(): void
    {
        $payload = $this->validPayload();
        unset($payload['voting_method']);

        $response = $this->postJson('voting/sessions', $payload);

        $response->assertCreated();
        $this->assertDatabaseHas((new VotingSession)->getTable(), [
            'list_id' => 1,
            'voting_method' => 'head_to_head',
        ]);
    }

    public function test_voting_method_rejects_an_unknown_method(): void
    {
        $payload = $this->validPayload();
        $payload['voting_method'] = 'not_a_method';

        $this->postJson('voting/sessions', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('voting_method');
    }

    public function test_items_are_required(): void
    {
        $payload = $this->validPayload();
        unset($payload['items']);

        $this->postJson('voting/sessions', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');
    }

    public function test_items_require_at_least_two(): void
    {
        $payload = $this->validPayload();
        $payload['items'] = [['type' => Candidate::class, 'id' => 1]];

        $this->postJson('voting/sessions', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('items');
    }

    public function test_item_type_and_id_are_required(): void
    {
        $payload = $this->validPayload();
        $payload['items'] = [
            ['id' => 1],
            ['type' => Candidate::class],
        ];

        $this->postJson('voting/sessions', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.type', 'items.1.id']);
    }

    public function test_item_id_must_be_integer(): void
    {
        $payload = $this->validPayload();
        $payload['items'][0]['id'] = 'not-an-int';

        $this->postJson('voting/sessions', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.id');
    }

    public function test_list_id_option_must_be_integer(): void
    {
        $payload = $this->validPayload();
        $payload['options'] = ['list_id' => 'nope'];

        $this->postJson('voting/sessions', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('options.list_id');
    }

    public function test_boolean_options_must_be_boolean(): void
    {
        $payload = $this->validPayload();
        $payload['options'] = ['ephemeral' => 'maybe'];

        $this->postJson('voting/sessions', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('options.ephemeral');
    }
}
