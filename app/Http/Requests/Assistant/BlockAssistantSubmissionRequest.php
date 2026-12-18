<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class BlockAssistantSubmissionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'data.attributes.userId' => ['required', 'integer', Rule::exists('users', 'id')],
            'data.attributes.reason' => ['required', 'string', 'max:2000'],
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
        Gate::authorize('block', [AssistantSubmissionBlock::class, $user]);

        return $user;
    }

    public function reason(): string
    {
        /** @var string $reason */
        $reason = $this->validated('data.attributes.reason');

        return $reason;
    }
}
