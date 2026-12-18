<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use App\Models\Assistants\AssistantReview;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * A data-less review transition (`POST …/transitions/{transition}`): the
 * route constraint closes the name space, the policy decides who may
 * trigger which transition.
 */
class ReviewTransitionAssistantRequest extends FormRequest
{
    public const TRANSITIONS = ['open', 'approve', 'deny', 'cancel', 'abort'];

    public function authorize(): bool
    {
        Gate::authorize('transition', [$this->route('assistant_review'), $this->transition()]);

        return true;
    }

    public function rules(): array
    {
        return [];
    }

    public function transition(): string
    {
        $transition = (string) $this->route('transition');

        if (!\in_array($transition, self::TRANSITIONS, true)) {
            abort(404);
        }

        return $transition;
    }
}
