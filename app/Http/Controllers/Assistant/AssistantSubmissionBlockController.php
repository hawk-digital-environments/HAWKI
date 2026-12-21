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
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;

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
    public function block(BlockAssistantSubmissionRequest $request): JsonResponse
    {
        $target = $this->targetUser($request->userId());
        Gate::authorize('block', [AssistantSubmissionBlock::class, $target]);

        $block = $this->blockService->block($target, $request->user(), $request->reason());

        return response()->json(['data' => [
            'type' => 'assistant-submission-blocks',
            'id' => (string) $block->getKey(),
            'attributes' => ['reason' => $block->reason],
        ]], JsonResponse::HTTP_CREATED);
    }

    /**
     * Lift the block of the target user (`actions/unblock`). The row is kept
     * as the audit trail; `lifted_at` is set.
     */
    public function unblock(UnblockAssistantSubmissionRequest $request): JsonResponse
    {
        $target = $this->targetUser($request->userId());
        Gate::authorize('unblock', [AssistantSubmissionBlock::class, $target]);

        $this->blockService->lift($target, $request->user());

        return response()->json(['data' => [
            'userId' => (string) $target->id,
            'lifted' => true,
        ]]);
    }

    private function targetUser(int $userId): User
    {
        return $this->users->findOneWithoutAnyScopes($userId) ?? abort(404);
    }
}
