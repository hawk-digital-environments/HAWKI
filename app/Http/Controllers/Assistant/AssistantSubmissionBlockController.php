<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\BlockAssistantSubmissionRequest;
use App\Http\Requests\Assistant\UnblockAssistantSubmissionRequest;
use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\User;
use App\Services\Assistant\AssistantSubmissionBlockService;
use App\Services\Users\Repositories\UserRepository;
use Illuminate\Support\Facades\Gate;
use LaravelJsonApi\Contracts\Routing\Route;
use LaravelJsonApi\Contracts\Store\Store as StoreContract;
use LaravelJsonApi\Core\Responses\DataResponse;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;
use LaravelJsonApi\Laravel\Http\Requests\ResourceQuery;
use Symfony\Component\HttpFoundation\Response;

class AssistantSubmissionBlockController extends Controller
{
    use Actions\FetchMany;

    public function __construct(
        private readonly AssistantSubmissionBlockService $blockService,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * Set or re-activate the block of the target user (`actions/block`).
     */
    public function block(
        BlockAssistantSubmissionRequest $request,
        Route $route,
        StoreContract $store,
    ): DataResponse {
        $target = $this->targetUser($request->userId());
        Gate::authorize('block', [AssistantSubmissionBlock::class, $target]);

        $block = $this->blockService->block($target, $request->user(), $request->reason());

        return $this->blockResponse($route, $store, $block)->didCreate();
    }

    /**
     * Lift the block of the target user (`actions/unblock`). The row is kept
     * as the audit trail; `lifted_at` is set. Nothing to lift answers 204.
     */
    public function unblock(
        UnblockAssistantSubmissionRequest $request,
        Route $route,
        StoreContract $store,
    ): DataResponse|Response {
        $target = $this->targetUser($request->userId());
        Gate::authorize('unblock', [AssistantSubmissionBlock::class, $target]);

        $block = $this->blockService->lift($target, $request->user());

        return null === $block
            ? response()->noContent()
            : $this->blockResponse($route, $store, $block);
    }

    private function targetUser(int $userId): User
    {
        return $this->users->findOneWithoutAnyScopes($userId) ?? abort(404);
    }

    /** The block as its schema renders it — the one shape every consumer parses. */
    private function blockResponse(Route $route, StoreContract $store, AssistantSubmissionBlock $block): DataResponse
    {
        $query = ResourceQuery::queryOne($route->resourceType());

        $block = $store->queryOne($route->resourceType(), $block)
            ->withQuery($query)
            ->first();

        return DataResponse::make($block)->withQueryParameters($query);
    }
}
