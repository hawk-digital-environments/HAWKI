<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantReviews;

use App\Models\Assistants\AssistantReview;
use App\Services\Assistant\Repositories\AssistantRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use LaravelJsonApi\Contracts\Server\Server;
use LaravelJsonApi\Eloquent\Fields\DateTime;
use LaravelJsonApi\Eloquent\Fields\ID;
use LaravelJsonApi\Eloquent\Fields\Relations\BelongsTo;
use LaravelJsonApi\Eloquent\Fields\Str;
use LaravelJsonApi\Eloquent\Filters\WhereIn;
use LaravelJsonApi\Eloquent\Pagination\PagePagination;
use LaravelJsonApi\Eloquent\Schema;

/**
 * A review row — one submission of an assistant. History is append-only;
 * decisions are transitions (`POST …/transitions/{transition}`), so only
 * `message` is writable here.
 */
class AssistantReviewSchema extends Schema
{
    public static string $model = AssistantReview::class;
    /** Depth 3 reaches the submitted row's settings' own `setting`. */
    protected int $maxDepth = 3;

    public function __construct(
        Server $server,
        private readonly AssistantRepository $assistantRepository,
    ) {
        parent::__construct($server);
    }

    public static function type(): string
    {
        return 'assistant-reviews';
    }

    public function fields(): array
    {
        return [
            ID::make(),
            Str::make('status')->readOnly(),
            Str::make('message'),
            Str::make('requested_release_stage')->readOnly(),
            DateTime::make('submitted_at')->readOnly(),
            DateTime::make('reviewed_at')->readOnly(),
            DateTime::make('created_at')->sortable()->readOnly(),
            DateTime::make('updated_at')->sortable()->readOnly(),
            BelongsTo::make('assistant')->readOnly(),
            BelongsTo::make('assistant_version', 'assistantVersion')->type('assistant-versions')->readOnly(),
            BelongsTo::make('reviewer', 'reviewer')->type('users')->readOnly(),
        ];
    }

    public function filters(): array
    {
        return [
            // Drives the review queue: filter[status]=open,in_progress (or
            // any other comma-separated set of review statuses).
            WhereIn::make('status')->delimiter(','),
        ];
    }

    public function pagination(): ?PagePagination
    {
        return PagePagination::make();
    }

    public function indexQuery(?Request $request, Builder $query): Builder
    {
        $user = $request?->user();

        if (null === $user) {
            return $query;
        }

        // Accessible reviews: own submissions plus own organizations' —
        // never another org's. Menu visibility is the probe's job.
        return $query->whereHas('assistant', fn (Builder $assistantQuery) => $this->assistantRepository->filterPrivilegedForUser($assistantQuery, $user));
    }
}
