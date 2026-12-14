<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UnpublishAssistantRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('unpublish', $this->route('assistant'));

        return true;
    }

    public function rules(): array
    {
        return [
            'data.attributes.note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function note(): ?string
    {
        $value = $this->validated('data.attributes.note');

        if (!\is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return '' === $trimmed ? null : $trimmed;
    }
}
