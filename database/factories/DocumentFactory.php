<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'conversation_id' => fn (array $attributes): int => Conversation::create([
                'participant_one_id' => $attributes['user_id'],
                'participant_two_id' => User::factory()->create()->id,
            ])->id,
            'title' => 'A little plan',
            'visibility' => 'personal',
            'category' => null,
            'tags' => [],
            'blocks' => [['id' => fake()->uuid(), 'type' => 'paragraph', 'text' => 'Make room for a good idea.', 'checked' => false]],
            'search_text' => 'a little plan make room for a good idea.',
        ];
    }
}
