<?php

declare(strict_types=1);

namespace Database\Factories\Assistants;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A content row of a bare identity (draft by default). Sensitive columns
 * (assistant_id, release_state, release_stage) are not mass-assignable.
 *
 * @extends Factory<AssistantVersion>
 */
class AssistantVersionFactory extends Factory
{
    protected $model = AssistantVersion::class;

    public function definition(): array
    {
        return [
            'assistant_id' => Assistant::factory()->bare(),
            'release_state' => AssistantReleaseState::DRAFT->value,
            'release_stage' => AssistantReleaseStage::DRAFT->value,
            'version' => 0,
            'name' => fake()->name(),
            'system_prompt' => fake()->sentence(),
            'greeting' => fake()->sentence(),
            'description' => fake()->sentence(),
            'detail_description' => fake()->paragraph(),
            'allow_remix' => fake()->boolean(),
            'allow_model_select' => fake()->boolean(),
            'category_id' => null,
            'model' => '',
            'max_tokens' => 0,
            'temp' => 0.0,
            'top_p' => 0.0,
        ];
    }

    public function newModel(array $attributes = []): AssistantVersion
    {
        return AssistantVersion::unguarded(static fn () => new AssistantVersion($attributes));
    }
}
