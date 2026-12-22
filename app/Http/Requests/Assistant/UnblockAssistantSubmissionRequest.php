<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Lift a user's submission block. Authorization needs the target user from
 * the body, so it runs after validation — in the controller.
 */
class UnblockAssistantSubmissionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'data.attributes.userId' => ['required', 'integer', Rule::exists('users', 'id')],
        ];
    }

    public function userId(): int
    {
        return (int) $this->validated('data.attributes.userId');
    }
}
