<?php

declare(strict_types=1);

namespace App\JsonApi\V1\Assistants;

use App\Models\Assistants\Assistant;
use App\Models\User;
use App\Policies\AssistantPolicy;
use App\Services\Assistant\Repositories\AssistantRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use LaravelJsonApi\Contracts\Server\Server;
use LaravelJsonApi\Eloquent\Fields\Boolean;
use LaravelJsonApi\Eloquent\Fields\DateTime;
use LaravelJsonApi\Eloquent\Fields\ID;
use LaravelJsonApi\Eloquent\Fields\Relations\BelongsTo;
use LaravelJsonApi\Eloquent\Fields\Relations\BelongsToMany;
use LaravelJsonApi\Eloquent\Fields\Relations\HasMany;
use LaravelJsonApi\Eloquent\Fields\Relations\HasOne;
use LaravelJsonApi\Eloquent\Fields\Str;
use LaravelJsonApi\Eloquent\Filters\Where;
use LaravelJsonApi\Eloquent\Filters\WhereHas;
use LaravelJsonApi\Eloquent\Pagination\PagePagination;
use LaravelJsonApi\Eloquent\QueryBuilder\ModelLoader;
use LaravelJsonApi\Eloquent\Schema;

/**
 * The assistant identity: handle, ownership, and its content rows (`draft`,
 * `release`, `pending_release`) as relationships. Content itself lives on
 * the `assistant-versions` resource.
 */
class AssistantSchema extends Schema
{
    public static string $model = Assistant::class;
    /** Depth 3 reaches a content row's settings' own `setting` (`draft.assistant_setting_values.setting`). */
    protected int $maxDepth = 3;

    public function __construct(
        Server $server,
        private AssistantRepository $repository,
    ) {
        parent::__construct($server);
    }

    public function fields(): array
    {
        return [
            ID::make(),
            Str::make('handle'),
            DateTime::make('created_at')->readOnly()->sortable(),
            DateTime::make('updated_at')->readOnly()->sortable(),
            Boolean::make('draft_locked')->readOnly(),
            Str::make('lock_reason')->readOnly(),
            Boolean::make('is_favorite')->readOnly(),
            HasOne::make('draft', 'draft')->type('assistant-versions')->readOnly(),
            HasOne::make('release', 'release')->type('assistant-versions')->readOnly(),
            HasOne::make('pending_release', 'pendingRelease')->type('assistant-versions')->readOnly(),
            HasMany::make('reviews', 'reviews')->type('assistant-reviews')->readOnly(),
            HasOne::make('assistant_category', 'assistantCategory')->type('assistant-categories')->readOnly(),
            BelongsTo::make('creator', 'creator')->type('users')->readOnly(),
            BelongsTo::make('remix_creator', 'remix_creator')->type('users')->readOnly(),
            BelongsTo::make('remixed_assistant', 'remixed_assistant')->type('assistants')->readOnly(),
            BelongsTo::make('organization', 'organization')->type('organizations')->readOnly(),
            BelongsToMany::make('shared_users', 'sharedUsers')->type('users')->readOnly(),
            HasMany::make('assistant_feedback', 'assistantFeedback')->type('assistant-feedback')->readOnly(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make($this, 'assistant_category'),
            AssistantNameFilter::make(),
            AssistantFavoriteFilter::make(),
            AssistantSharedWithUserFilter::make(),
            AssistantCreatorFilter::make(),
            AssistantModelAvailableFilter::make(),
            AssistantReviewStatusFilter::make(),
            AssistantReleaseStageFilter::make(),
            AssistantDraftOnlyFilter::make(),
            Where::make('handle')->singular(),
        ];
    }

    public function pagination(): ?PagePagination
    {
        return PagePagination::make();
    }

    /**
     * Share pivots ride along on every query, so the action links' update
     * gate can check the edit grant from loaded data — one pivot query per
     * page instead of one exists() per assistant (see canEditViaShare()).
     */
    public function with(): array
    {
        return [...parent::with(), 'sharedUserPivots'];
    }

    /**
     * Every listed identity, narrowed to what the user may see, with the
     * derived flags hydrated. A sensitive relationship requested through
     * `include` narrows the collection further, to the assistants the user
     * may read that relationship for — the public tier never receives it.
     */
    public function indexQuery(?Request $request, Builder $query): Builder
    {
        $user = $request?->user();

        if (null === $user) {
            return $query;
        }

        $query = $this->repository
            ->filterVisibleForUser($query, $user)
            ->withCount(['favoritedByUsers as is_favorite' => static fn ($q) => $q->where('user_id', $user->id)])
            ->withCount($this->repository->draftLockCountConstraints());

        $paths = collect(explode(',', (string) $request->query('include', '')))->filter();

        if ($paths->contains(static fn (string $path): bool => AssistantPolicy::includeNeedsPrivilegedTier($path))) {
            return $this->repository->filterPrivilegedForUser($query, $user);
        }

        return $query;
    }

    /**
     * Hydrate the per-user `is_favorite` flag and the derived draft lock on
     * every model the framework serialises through the single-resource /
     * store / update / related paths.
     *
     * The framework's `QueryOne`, `ModelHydrator` and relation hydrators all
     * route through here, so loading the counts here covers show, store,
     * update, and all custom controller actions that re-fetch via `queryOne`.
     * The index path is unaffected: `QueryAll` never calls loaderFor, it uses
     * {@see indexQuery()} which already loads the counts in batch.
     *
     * @param Assistant|\Illuminate\Database\Eloquent\Collection<int, Assistant> $modelOrModels
     */
    public function loaderFor($modelOrModels): ModelLoader
    {
        $loader = parent::loaderFor($modelOrModels);

        $user = app(Request::class)->user();

        if (null !== $user) {
            $modelOrModels->loadCount([
                'favoritedByUsers as is_favorite' => static fn ($q) => $q->where('user_id', $user->id),
                ...$this->repository->draftLockCountConstraints(),
            ]);
        }

        return $loader;
    }
}
