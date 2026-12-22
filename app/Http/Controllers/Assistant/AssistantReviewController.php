<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\AssistantReviewPermissionsRequest;
use App\Http\Requests\Assistant\ReviewTransitionAssistantRequest;
use App\Models\Assistants\AssistantReview;
use App\Services\Assistant\AssistantReviewService;
use App\Services\Assistant\Values\AssistantReviewTransition;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use LaravelJsonApi\Contracts\Routing\Route;
use LaravelJsonApi\Contracts\Store\Store as StoreContract;
use LaravelJsonApi\Core\Responses\DataResponse;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;
use LaravelJsonApi\Laravel\Http\Requests\ResourceQuery;

class AssistantReviewController extends Controller
{
    use Actions\FetchMany;
    use Actions\FetchOne;
    use Actions\Update;

    public function __construct(private readonly AssistantReviewService $reviewService)
    {
    }

    /**
     * The `actions/permissions` probe: the class-level `updateAny` verdict
     * for the signed-in user, in the action-links ALLOWED/DENIED vocabulary.
     * Visibility only; the per-review policies stay the boundary.
     */
    public function permissions(AssistantReviewPermissionsRequest $request): JsonResponse
    {
        $response = Gate::inspect('updateAny', AssistantReview::class);

        return response()->json(['data' => [
            'updateAny' => $response->allowed() ? 'ALLOWED' : 'DENIED',
        ]]);
    }

    /**
     * A data-less review transition. Evaluation order: policy (403) ran in
     * the request; the service checks the record conditions (422) before the
     * machine decides legality (422) — nothing is written before all pass.
     *
     * @return DataResponse
     */
    public function transition(
        ReviewTransitionAssistantRequest $request,
        Route $route,
        StoreContract $store,
        AssistantReview $assistant_review,
    ): Responsable {
        $actor = $request->user();

        $review = match ($request->transition()) {
            AssistantReviewTransition::OPEN => $this->reviewService->open($assistant_review, $actor),
            AssistantReviewTransition::APPROVE => $this->reviewService->approve($assistant_review, $actor),
            AssistantReviewTransition::DENY => $this->reviewService->deny($assistant_review, $actor),
            AssistantReviewTransition::CANCEL => $this->reviewService->cancel($assistant_review, $actor),
            AssistantReviewTransition::ABORT => $this->reviewService->abort($assistant_review, $actor),
        };

        $query = ResourceQuery::queryOne($route->resourceType());

        $review = $store->queryOne($route->resourceType(), $review)
            ->withQuery($query)
            ->first();

        return DataResponse::make($review)->withQueryParameters($query);
    }
}
