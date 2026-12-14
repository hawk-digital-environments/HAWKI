<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantVersions;

use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\System\UserTypes\UserContext;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use LaravelJsonApi\Contracts\Server\Server;
use LaravelJsonApi\Eloquent\Fields\ArrayList;
use LaravelJsonApi\Eloquent\Fields\Boolean;
use LaravelJsonApi\Eloquent\Fields\DateTime;
use LaravelJsonApi\Eloquent\Fields\ID;
use LaravelJsonApi\Eloquent\Fields\Number;
use LaravelJsonApi\Eloquent\Fields\Relations\BelongsTo;
use LaravelJsonApi\Eloquent\Fields\Relations\BelongsToMany;
use LaravelJsonApi\Eloquent\Fields\Relations\HasMany;
use LaravelJsonApi\Eloquent\Fields\Relations\HasOne;
use LaravelJsonApi\Eloquent\Fields\Str;
use LaravelJsonApi\Eloquent\Schema;

/**
 * A content row of an assistant (draft, approved, or release). Content
 * fields are writable on draft rows only; `warning` is the one writable
 * field of a release row. The guards live in AssistantVersionsController.
 */
class AssistantVersionSchema extends Schema
{
    public static string $model = AssistantVersion::class;
    protected bool $selfLink = false;
    protected int $maxDepth = 2;

    public function __construct(
        Server $server,
        private AssistantRepository $repository,
        private readonly UserContext $userContext,
        private readonly GateContract $gate,
    ) {
        parent::__construct($server);
    }

    public static function type(): string
    {
        return 'assistant-versions';
    }

    public function fields(): array
    {
        return [
            ID::make(),
            Str::make('name'),
            Str::make('system_prompt'),
            Str::make('greeting'),
            Str::make('description'),
            Str::make('detail_description'),
            Boolean::make('allow_remix'),
            Boolean::make('allow_model_select'),
            Str::make('model'),
            ArrayList::make('capabilities')
                ->extractUsing(function (AssistantVersion $version) {
                    // Per-row visibility: `->hidden()` only receives the request, never the model.
                    $user = $this->userContext->getUser();

                    if (!$user instanceof User) {
                        return null;
                    }

                    return $this->gate->allows('viewCapabilities', $version)
                        ? $version->capabilities
                        : null;
                }),
            Number::make('max_tokens'),
            Number::make('temp'),
            Number::make('top_p'),
            Str::make('release_state')->readOnly(),
            Number::make('version')->readOnly(),
            Str::make('release_stage')->readOnly(),
            Str::make('release_note')->readOnly(),
            Str::make('warning'),
            DateTime::make('published_at')->readOnly(),
            Boolean::make('draft_locked')->readOnly(),
            DateTime::make('created_at')->readOnly()->sortable(),
            DateTime::make('updated_at')->readOnly()->sortable(),
            BelongsTo::make('assistant_category', 'assistantCategory')->type('assistant-categories'),
            HasOne::make('assistant_avatar', 'assistantAvatar')->type('assistant-avatars')->readOnly(),
            HasMany::make('assistant_setting_values', 'settingValues')->type('assistant-setting-values')->readOnly(),
            HasMany::make('assistant_user_prompts', 'assistantUserPrompts')->type('assistant-user-prompts')->readOnly(),
            BelongsToMany::make('ai_tools', 'ai_tools'),
            BelongsToMany::make('assistant_tags', 'assistantTags')->type('assistant-tags'),
            HasMany::make('assistant_attachments', 'assistantAttachments')->type('assistant-attachments')->readOnly(),
            HasMany::make('reviews', 'reviews')->type('assistant-reviews')->readOnly(),
            BelongsTo::make('assistant', 'assistant')->type('assistants')->readOnly(),
        ];
    }

    public function filters(): array
    {
        return [];
    }

    /**
     * Rows are readable by the privileged tier only (creator, edit-granted
     * sharee, org admin) — a draft or a release in preparation is never
     * public content. The per-row `view` policy is the boundary for single
     * rows; this scopes any collection read.
     */
    public function indexQuery(?Request $request, Builder $query): Builder
    {
        $user = $request?->user();

        if (null === $user) {
            return $query;
        }

        return $query->whereHas('assistant', fn (Builder $assistantQuery) => $this->repository->filterPrivilegedForUser($assistantQuery, $user));
    }

    /**
     * Hydrate the derived draft lock on every serialised row (mirrors the
     * identity's lock; always false on non-draft rows).
     *
     * @param AssistantVersion|\Illuminate\Database\Eloquent\Collection<int, AssistantVersion> $modelOrModels
     */
    public function loaderFor($modelOrModels): \LaravelJsonApi\Eloquent\QueryBuilder\ModelLoader
    {
        $loader = parent::loaderFor($modelOrModels);

        $modelOrModels->loadCount([
            'lockReviews as lock_review_count',
            'approvedSiblings as approved_row_count',
        ]);

        return $loader;
    }
}
