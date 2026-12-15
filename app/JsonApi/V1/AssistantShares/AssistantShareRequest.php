<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantShares;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantSharedUser;
use App\Services\Assistant\Values\AssistantShareRole;
use App\Services\Users\Repositories\UserRepository;
use Illuminate\Validation\Rule;
use LaravelJsonApi\Laravel\Http\Requests\ResourceRequest;
use LaravelJsonApi\Validation\Rule as JsonApiRule;

class AssistantShareRequest extends ResourceRequest
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function rules(): array
    {
        $role = [Rule::enum(AssistantShareRole::class)];

        if ($this->isUpdating()) {
            // Only the role changes; assistant and user stay fixed.
            return ['role' => ['sometimes', 'required', ...$role]];
        }

        return [
            'role' => ['required', ...$role],
            'assistant' => ['required', JsonApiRule::toOne()],
            'user' => ['required', JsonApiRule::toOne(), $this->shareableTarget(...)],
        ];
    }

    /**
     * The target must be a real human user (not removed, no system/app
     * account), not the creator, and not on either list yet.
     */
    private function shareableTarget(string $attribute, mixed $value, \Closure $fail): void
    {
        $userId = $value['id'] ?? null;
        $assistant = Assistant::find($this->input('data.relationships.assistant.data.id'));

        if (!is_numeric($userId) || null === $assistant) {
            return;
        }

        $userId = (int) $userId;

        if ($userId === $assistant->creator_id || [] === $this->users->findShareableIds([$userId])) {
            $fail('This user cannot be shared with.');

            return;
        }

        $alreadyShared = AssistantSharedUser::query()
            ->where('assistant_id', $assistant->id)
            ->where('user_id', $userId)
            ->exists();

        if ($alreadyShared) {
            $fail('This user is already shared with; change the role of the existing share instead.');
        }
    }
}
