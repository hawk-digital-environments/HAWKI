<?php

declare(strict_types=1);

namespace App\JsonApi\V1\Assistants;

use App\Models\Assistants\Assistant;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ReleaseAssistantRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('release', $this->route('assistant'));

        return true;
    }

    public function rules(): array
    {
        return [
            'data.attributes.release_stage' => [
                'required',
                'string',
                Rule::in([
                    AssistantReleaseStage::PRIVATE->value,
                    AssistantReleaseStage::ORGANIZATIONAL->value,
                    AssistantReleaseStage::FEDERATED->value,
                ]),
            ],
            'data.attributes.note' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ];
    }

    public function releaseStage(): AssistantReleaseStage
    {
        /** @var string $value */
        $value = $this->validated('data.attributes.release_stage');

        return AssistantReleaseStage::from($value);
    }

    /**
     * The optional release note the author attached to this submission.
     * Null when omitted, blank, or whitespace.
     */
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
