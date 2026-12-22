<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantReviews;

use Illuminate\Validation\Validator;
use LaravelJsonApi\Laravel\Http\Requests\ResourceRequest;

/**
 * Only `message` is writable on a review: the reviewer's global denial
 * message, or a short approval note. Decisions are transitions.
 */
class AssistantReviewRequest extends ResourceRequest
{
    public function rules(): array
    {
        return [
            'message' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * `status` left the schema, so it escapes field validation — reject it
     * explicitly instead of dropping a client's decision silently.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (\array_key_exists('status', (array) $this->json('data.attributes'))) {
                $validator->errors()->add('data.attributes.status', 'The review status is not writable; post a transition instead.');
            }
        });
    }
}
