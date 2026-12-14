<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UnblockAssistantSubmissionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'data.attributes.userId' => ['required', 'integer', Rule::exists('users', 'id')],
        ];
    }

    /**
     * Authorization needs the target user from the body, so it runs after
     * validation (see the controller).
     */
    public function targetUser(): User
    {
        /** @var User $user */
        $user = User::withoutGlobalScopes()->findOrFail((int) $this->validated('data.attributes.userId'));

        // The target is a user, but the ability lives on the block resource's policy.
        Gate::authorize('unblock', [AssistantSubmissionBlock::class, $user]);

        return $user;
    }
}
