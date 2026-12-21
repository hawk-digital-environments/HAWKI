<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Set or re-activate a user's submission block. Authorization needs the
 * target user from the body, so it runs after validation — in the controller.
 */
class BlockAssistantSubmissionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'data.attributes.userId' => ['required', 'integer', Rule::exists('users', 'id')],
            'data.attributes.reason' => ['required', 'string', 'max:2000'],
        ];
    }

    public function userId(): int
    {
        return (int) $this->validated('data.attributes.userId');
    }

    public function reason(): string
    {
        /** @var string $reason */
        $reason = $this->validated('data.attributes.reason');

        return $reason;
    }
}
