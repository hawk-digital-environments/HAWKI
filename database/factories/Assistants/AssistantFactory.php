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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * Builds an assistant identity together with its content rows.
 *
 * By default a created assistant owns one release row in stage `private`
 * (the pre-split factory default). Content attributes passed to create()
 * land on that row; an explicit `release_stage` of `draft` yields a draft
 * row instead. The states tune the rows: {@see bare()} (no rows),
 * {@see draftOnly()}, {@see released()}.
 *
 * @extends Factory<Assistant>
 */
class AssistantFactory extends Factory
{
    protected $model = Assistant::class;

    /**
     * Row plans collected from the state attributes while models are built
     * (`__bare`, `__rows`, `__extra_rows` never reach the identity row).
     *
     * @var list<array{bare: bool, rows: list<array<string, mixed>>, extra: list<array<string, mixed>>}>
     */
    private array $rowPlans = [];

    /**
     * Attributes that belong to a content row rather than the identity.
     */
    private const CONTENT_ATTRIBUTES = [
        'name',
        'system_prompt',
        'greeting',
        'description',
        'detail_description',
        'allow_remix',
        'category_id',
        'allow_model_select',
        'model',
        'capabilities',
        'max_tokens',
        'temp',
        'top_p',
        'warning',
        'release_note',
        'published_at',
        'version',
    ];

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
     * @param array<string, mixed> $attributes
     *
     * @return Assistant|Collection<int, Assistant>
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        [$identityAttributes, $contentAttributes, $stage] = self::split($attributes);

        // state() is immutable and returns a new instance; the rows must be
        // seeded on the instance that carries the resulting state.
        $factory = [] !== $identityAttributes ? $this->state($identityAttributes) : $this;

        return $factory->createWithRows($contentAttributes, $stage, $parent);
    }

    /**
     * Runs the base create() and seeds the content rows according to the
     * collected row plans ({@see bare()}, {@see released()}, …).
     *
     * @param array<string, mixed> $content
     */
    public function createWithRows(array $content, AssistantReleaseStage $stage, ?Model $parent = null)
    {
        $result = parent::create([], $parent);

        $models = $result instanceof Collection ? $result : collect([$result]);

        foreach ($models as $assistant) {
            $plan = array_shift($this->rowPlans) ?? ['bare' => false, 'rows' => [], 'extra' => []];
            $this->applyRowPlan($assistant, $content, $stage, $plan);
        }

        return $result;
    }

    /**
     * Sensitive fields (creator_id, organization_id, ...) are intentionally
     * not mass-assignable on the model.
     */
    public function newModel(array $attributes = []): Assistant
    {
        // The base factory also calls newModel() without attributes to build
        // collections; only real builds carry the row-state keys.
        if (isset($attributes['__bare']) || isset($attributes['__rows']) || isset($attributes['__extra_rows'])) {
            $this->rowPlans[] = [
                'bare' => (bool) ($attributes['__bare'] ?? false),
                'rows' => \is_array($attributes['__rows'] ?? null) ? $attributes['__rows'] : [],
                'extra' => \is_array($attributes['__extra_rows'] ?? null) ? $attributes['__extra_rows'] : [],
            ];
        }
        unset($attributes['__bare'], $attributes['__rows'], $attributes['__extra_rows']);

        return Assistant::unguarded(static fn () => new Assistant($attributes));
    }

    /**
     * No content row at all — for tests that create their rows explicitly.
     */
    public function bare(): static
    {
        return $this->state(['__bare' => true]);
    }

    /**
     * @param array<string, mixed> $content
     */
    public function released(AssistantReleaseStage|string $stage = AssistantReleaseStage::PRIVATE, array $content = []): static
    {
        $resolvedStage = $stage instanceof AssistantReleaseStage ? $stage : AssistantReleaseStage::from($stage);

        return $this->state([
            '__bare' => true,
            '__rows' => [['state' => AssistantReleaseState::RELEASE, 'stage' => $resolvedStage, 'content' => $content]],
        ]);
    }

    /**
     * @param array<string, mixed> $content
     */
    public function draftOnly(array $content = []): static
    {
        return $this->state([
            '__bare' => true,
            '__rows' => [['state' => AssistantReleaseState::DRAFT, 'stage' => AssistantReleaseStage::DRAFT, 'content' => $content]],
        ]);
    }

    /**
     * A draft row next to the default release row.
     *
     * @param array<string, mixed> $content
     */
    public function withDraft(array $content = []): static
    {
        return $this->state([
            '__extra_rows' => [['state' => AssistantReleaseState::DRAFT, 'stage' => AssistantReleaseStage::DRAFT, 'content' => $content]],
        ]);
    }

    /**
     * @param array<string, mixed> $content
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
            'category_id' => AssistantCategory::query()->inRandomOrder()->value('id') ?? AssistantCategory::factory()->create()->getKey(),
            'model' => self::resolveDefaultModelIdentifier(),
            'max_tokens' => fake()->numberBetween(100, 4096),
            'temp' => fake()->randomFloat(2, 0, 1),
            'top_p' => fake()->randomFloat(2, 0, 1),
            'capabilities' => null,
            'warning' => null,
            'release_note' => null,
            'published_at' => AssistantReleaseState::RELEASE === $state ? now() : null,
        ];

        /** @var AssistantVersion $version */
        $version = AssistantVersion::unguarded(
            static fn (): AssistantVersion => AssistantVersion::query()->create(array_merge($defaults, $overrides)),
        );

        return $version;
    }

    /**
     * @param array<string, mixed>                                                              $content
     * @param array{bare: bool, rows: list<array<string, mixed>>, extra: list<array<string, mixed>>} $plan
     */
    private function applyRowPlan(Assistant $assistant, array $content, AssistantReleaseStage $stage, array $plan): void
    {
        $rows = $plan['bare']
            ? $plan['rows']
            : [['state' => AssistantReleaseStage::DRAFT === $stage ? AssistantReleaseState::DRAFT : AssistantReleaseState::RELEASE, 'stage' => $stage, 'content' => []]];

        $identityAttributes = [];

        foreach ([...$rows, ...$plan['extra']] as $row) {
            [$identity, $rowContent] = self::partition(array_merge($row['content'], $content));
            $identityAttributes = [...$identityAttributes, ...$identity];

            self::createContentRow($assistant, $row['state'], $row['stage'], $rowContent);
        }

        if ([] !== $identityAttributes) {
            // Identity keys handed in beside row content land on the identity;
            // a direct write keeps the factory's event-free character.
            $assistant->newQueryWithoutScopes()->whereKey($assistant->getKey())->update($identityAttributes);
            $assistant->fill($identityAttributes)->syncOriginal();
        }

        $assistant->unsetRelation('assistantVersions');
    }

    /**
     * Splits attributes into identity attributes and content-row attributes.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function partition(array $attributes): array
    {
        $identity = [];
        $content = [];

        foreach ($attributes as $key => $value) {
            if ('release_stage' === $key) {
                continue;
            }

            if (\in_array($key, self::CONTENT_ATTRIBUTES, true)) {
                $content[$key] = $value;
                continue;
            }

            $identity[$key] = $value;
        }

        return [$identity, $content];
    }

    /**
     * Splits create() attributes into identity attributes, content-row
     * attributes, and the stage the default row is created in.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: AssistantReleaseStage}
     */
    private static function split(array $attributes): array
    {
        [$identity, $content] = self::partition($attributes);
        $stage = AssistantReleaseStage::PRIVATE;

        if (isset($attributes['release_stage'])) {
            $stage = $attributes['release_stage'] instanceof AssistantReleaseStage
                ? $attributes['release_stage']
                : AssistantReleaseStage::from((string) $attributes['release_stage']);
        }

        return [$identity, $content, $stage];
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
