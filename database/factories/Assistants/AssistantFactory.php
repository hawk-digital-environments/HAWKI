<?php

declare(strict_types=1);

namespace Database\Factories\Assistants;

use App\Models\Ai\AiModel;
use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantCategory;
use App\Models\Assistants\AssistantVersion;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Assistant>
 */
class AssistantFactory extends Factory
{
    protected $model = Assistant::class;

    public function definition(): array
    {
        return [
            'handle' => fake()->unique()->slug(3),
            'creator_id' => User::factory(),
            'remixed_creator_id' => null,
            'remixed_assistant_id' => null,
            'organization_id' => static fn () => Organization::first()?->id,
        ];
    }

    /**
     * Sensitive fields (creator_id, organization_id, ...) are intentionally
     * not mass-assignable on the model.
     */
    public function newModel(array $attributes = []): Assistant
    {
        return Assistant::unguarded(static fn () => new Assistant($attributes));
    }

    /**
     * @param array<string, mixed> $content
     */
    public function released(
        AssistantReleaseStage|string $stage = AssistantReleaseStage::PRIVATE,
        array $content = [],
    ): static {
        $resolvedStage = $stage instanceof AssistantReleaseStage
            ? $stage
            : AssistantReleaseStage::from($stage);

        return $this->afterCreating(static function (Assistant $assistant) use ($resolvedStage, $content): void {
            self::createContentRow(
                $assistant,
                AssistantReleaseState::RELEASE,
                $resolvedStage,
                array_merge(['published_at' => now()], $content),
            );
        });
    }

    /**
     * @param array<string, mixed> $content
     */
    public function draftOnly(array $content = []): static
    {
        return $this->afterCreating(static function (Assistant $assistant) use ($content): void {
            self::createContentRow(
                $assistant,
                AssistantReleaseState::DRAFT,
                AssistantReleaseStage::DRAFT,
                $content,
            );
        });
    }

    /**
     * @param array<string, mixed> $content
     */
    public function withDraft(array $content = []): static
    {
        return $this->draftOnly($content);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function createContentRow(
        Assistant $assistant,
        AssistantReleaseState $state,
        AssistantReleaseStage $stage,
        array $overrides = [],
    ): AssistantVersion {
        $defaults = [
            'assistant_id' => $assistant->id,
            'release_state' => $state,
            'release_stage' => $stage,
            'version' => 0,
            'name' => fake()->name(),
            'system_prompt' => fake()->sentence(),
            'greeting' => fake()->sentence(),
            'description' => fake()->sentence(),
            'detail_description' => fake()->paragraph(),
            'allow_remix' => fake()->boolean(),
            'allow_model_select' => fake()->boolean(),
            'category_id' => AssistantCategory::query()->inRandomOrder()->value('id')
                ?? AssistantCategory::factory()->create()->getKey(),
            'model' => self::resolveDefaultModelIdentifier(),
            'max_tokens' => fake()->numberBetween(100, 4096),
            'temp' => fake()->randomFloat(2, 0, 1),
            'top_p' => fake()->randomFloat(2, 0, 1),
            'capabilities' => null,
            'warning' => null,
            'release_note' => null,
            'published_at' => null,
        ];

        /** @var AssistantVersion $version */
        $version = AssistantVersion::unguarded(
            static fn (): AssistantVersion => AssistantVersion::query()->create(array_merge($defaults, $overrides)),
        );

        return $version;
    }

    private static function resolveDefaultModelIdentifier(): string
    {
        return AiModel::query()
            ->where('model_id', config('model_providers.default_models.default_model'))
            ->where('active', true)
            ->whereHas('provider', static fn ($provider) => $provider->where('active', true))
            ->get()
            ->map(static fn (AiModel $model) => $model->getIdentifier())
            ->first()
            ?? AiModel::query()
                ->where('active', true)
                ->whereHas('provider', static fn ($provider) => $provider->where('active', true))
                ->inRandomOrder()
                ->get()
                ->map(static fn (AiModel $model) => $model->getIdentifier())
                ->first()
            ?? 'openAi/gpt-6.1-terra';
    }
}
