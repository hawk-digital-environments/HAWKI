<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Models\Assistants\AssistantVersion;
use App\Models\Assistants\AssistantUserPrompt;
use App\Services\Assistant\Events\AssistantUpdatedEvent;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;

class AssistantUserPromptController extends Controller
{
    use Actions\Destroy;
    use Actions\Store;

    public function __construct(private readonly EventDispatcher $events)
    {
    }

    /**
     * After creating the prompt, announce the content change.
     *
     * @param mixed $request
     * @param mixed $query
     */
    public function created(AssistantUserPrompt $model, $request, $query): void
    {
        $this->recordUpdate($model->assistantVersion);
    }

    /**
     * After deleting the prompt, announce the content change.
     *
     * @param mixed $request
     */
    public function deleted(AssistantUserPrompt $model, $request): void
    {
        $this->recordUpdate($model->assistantVersion);
    }

    /**
     * Content changes are announced for the row they landed on.
     */
    private function recordUpdate(AssistantVersion $version): void
    {
        $this->events->dispatch(new AssistantUpdatedEvent($version, ['assistant_user_prompts']));
    }
}
