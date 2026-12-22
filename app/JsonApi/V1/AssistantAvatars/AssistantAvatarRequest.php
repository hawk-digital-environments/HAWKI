<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantAvatars;

use App\Models\Assistants\AssistantAvatar;
use App\Services\Assistant\Values\AssistantFieldRules;
use LaravelJsonApi\Laravel\Http\Requests\ResourceRequest;
use LaravelJsonApi\Validation\Rule as JsonApiRule;

class AssistantAvatarRequest extends ResourceRequest
{
    public function rules(): array
    {
        if ($this->isUpdating()) {
            return [
                'name' => ['sometimes', ...AssistantFieldRules::avatarEmoji()],
                'icon_css' => ['sometimes', ...AssistantFieldRules::iconCss()],
            ];
        }

        return [
            'name' => ['present', ...AssistantFieldRules::avatarEmoji()],
            'icon_css' => ['present', ...AssistantFieldRules::iconCss()],
            'assistant_version' => [
                'required',
                JsonApiRule::toOne(),
                // A content row may have at most one avatar (enforced by a DB
                // unique index on assistant_version_id). Surface the conflict as
                // 422 here rather than letting the INSERT fail with a 500.
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    $versionId = $value['id'] ?? null;

                    if (null !== $versionId && AssistantAvatar::query()->where('assistant_version_id', $versionId)->exists()) {
                        $fail('An avatar already exists for this assistant version.');
                    }
                },
            ],
        ];
    }
}
