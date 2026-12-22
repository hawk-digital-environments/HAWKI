<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\JsonApi\V1\AssistantAvatars\AssistantAvatarRequest;
use App\Models\Assistants\AssistantAvatar;
use App\Services\Assistant\AssistantDraftService;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;

class AssistantAvatarController extends Controller
{
    use Actions\Destroy;
    use Actions\FetchMany;
    use Actions\FetchOne;
    use Actions\FetchRelated;
    use Actions\FetchRelationship;
    use Actions\Store;
    use Actions\Update;

    public function __construct(private readonly AssistantDraftService $draftService)
    {
    }

    public function creating(AssistantAvatarRequest $request): void
    {
        $this->draftService->assertChildrenWritableOn((int) ((array) $request->validated('assistant_version'))['id']);
    }

    /**
     * @param mixed $request
     * @param mixed $query
     */
    public function updating(AssistantAvatar $avatar, $request, $query): void
    {
        $this->draftService->assertChildrenWritable($avatar->assistantVersion);
    }

    /**
     * @param mixed $request
     */
    public function deleting(AssistantAvatar $avatar, $request): void
    {
        $this->draftService->assertChildrenWritable($avatar->assistantVersion);
    }
}
