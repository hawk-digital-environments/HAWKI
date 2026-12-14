<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Models\Assistants\AssistantVersion;
use App\Models\Assistants\AssistantSettingValue;
use App\Services\Assistant\Events\AssistantUpdatedEvent;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;

class AssistantSettingValueController extends Controller
{
    use Actions\Destroy;
    use Actions\FetchMany;
    use Actions\FetchOne;
    use Actions\FetchRelated;
    use Actions\FetchRelationship;
    use Actions\Store;
    use Actions\Update;

    public function __construct(private readonly EventDispatcher $events)
    {
    }

    /**
     * After create/update, announce the content change.
     *
     * @param mixed $request
     * @param mixed $query
     */
    public function saved(AssistantSettingValue $model, $request, $query): void
    {
        $this->recordUpdate($model->assistantVersion);
    }

    /**
     * After delete, announce the content change.
     *
     * @param mixed $request
     */
    public function deleted(AssistantSettingValue $model, $request): void
    {
        $this->recordUpdate($model->assistantVersion);
    }

    /**
     * Content changes are announced for the row they landed on.
     */
    private function recordUpdate(AssistantVersion $version): void
    {
        $this->events->dispatch(new AssistantUpdatedEvent($version, ['assistant_setting_values']));
    }
}
