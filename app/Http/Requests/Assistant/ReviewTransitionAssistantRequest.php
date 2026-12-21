<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use App\Models\Assistants\AssistantReview;
use App\Services\Assistant\Values\AssistantReviewTransition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * A data-less review transition (`POST …/transitions/{transition}`): the
 * route constraint closes the name space, the policy decides who may
 * trigger which transition.
 */
class ReviewTransitionAssistantRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('transition', [$this->route('assistant_review'), $this->transition()]);

        return true;
    }

    public function rules(): array
    {
        return [];
    }

    public function transition(): AssistantReviewTransition
    {
        return AssistantReviewTransition::tryFrom((string) $this->route('transition')) ?? abort(404);
    }
}
