<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\JsonApi\V1\AssistantVersions\AssistantVersionRequest;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\AssistantDraftService;
use App\Services\Assistant\Events\AssistantUpdatedEvent;
use App\Services\Assistant\Exceptions\AssistantVersionNotEditableException;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Support\Responsable;
use LaravelJsonApi\Contracts\Routing\Route;
use LaravelJsonApi\Contracts\Store\Store as StoreContract;
use LaravelJsonApi\Core\Responses\DataResponse;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;
use LaravelJsonApi\Laravel\Http\Requests\ResourceQuery;
use LaravelJsonApi\Laravel\Http\Requests\ResourceRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * The content rows of an assistant. Creating means "give this identity a
 * fresh draft"; content writes land on draft rows only — the guards run
 * before any write.
 */
class AssistantVersionsController extends Controller
{
    use Actions\AttachRelationship;
    use Actions\Destroy;
    use Actions\DetachRelationship;
    use Actions\FetchOne;
    use Actions\FetchRelated;
    use Actions\FetchRelationship;
    use Actions\Update;
    use Actions\UpdateRelationship;

    public function __construct(
        private readonly AssistantDraftService $draftService,
        private readonly AssistantRepository $assistantRepository,
        private readonly Dispatcher $events,
    ) {
    }

    /**
     * Create the draft of the identity named in the body: cloned from the
     * release row, or empty when the identity never released.
     *
     * @return DataResponse
     */
    public function store(Route $route, StoreContract $store): Responsable
    {
        /** @var AssistantVersionRequest $request */
        $request = ResourceRequest::forResource(
            $resourceType = $route->resourceType(),
        );
        $query = ResourceQuery::queryOne($resourceType);

        $draft = $this->draftService->createDraft($request->identity($this->assistantRepository));
        $draft = $store->queryOne($resourceType, $draft)
            ->withQuery($query)
            ->first();

        return DataResponse::make($draft)
            ->withQueryParameters($query)
            ->didCreate();
    }

    /**
     * The record condition of every write, evaluated before it: the row's
     * state decides which keys it takes (422), and a draft must be unlocked.
     *
     * @param mixed $query
     */
    public function updating(AssistantVersion $version, AssistantVersionRequest $request, $query): ?Response
    {
        $this->assertWriteAllowed($version, ...$request->writtenKeys());

        return null;
    }

    /**
     * @param mixed $request
     * @param mixed $query
     */
    public function updated(AssistantVersion $version, $request, $query): void
    {
        $changedKeys = array_values(array_filter(
            array_keys($version->getChanges()),
            static fn (string $key): bool => 'updated_at' !== $key,
        ));

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        foreach (['assistant_tags', 'ai_tools'] as $relationship) {
            if (isset($validated[$relationship])) {
                $changedKeys[] = $relationship;
            }
        }

        if ([] !== $changedKeys) {
            $this->events->dispatch(new AssistantUpdatedEvent($version, $changedKeys));
        }
    }

    /**
     * Discard the draft (the builder-exit "decline"); the cascade removes its
     * children and files row by row.
     *
     * @param mixed $request
     */
    public function deleting(AssistantVersion $version, $request): ?Response
    {
        $this->draftService->discard($version);

        return response()->noContent();
    }

    /**
     * @param mixed $request
     */
    public function updatingAiTools(AssistantVersion $version, $request, $query): void
    {
        $this->assertWriteAllowed($version, [], ['ai_tools']);
    }

    /**
     * @param mixed $request
     */
    public function attachingAiTools(AssistantVersion $version, $request, $query): void
    {
        $this->assertWriteAllowed($version, [], ['ai_tools']);
    }

    /**
     * @param mixed $request
     */
    public function detachingAiTools(AssistantVersion $version, $request, $query): void
    {
        $this->assertWriteAllowed($version, [], ['ai_tools']);
    }

    /**
     * @param mixed $request
     */
    public function updatingAssistantTags(AssistantVersion $version, $request, $query): void
    {
        $this->assertWriteAllowed($version, [], ['assistant_tags']);
    }

    /**
     * @param mixed $request
     */
    public function attachingAssistantTags(AssistantVersion $version, $request, $query): void
    {
        $this->assertWriteAllowed($version, [], ['assistant_tags']);
    }

    /**
     * @param mixed $request
     */
    public function detachingAssistantTags(AssistantVersion $version, $request, $query): void
    {
        $this->assertWriteAllowed($version, [], ['assistant_tags']);
    }

    /**
     * @param list<string> $attributeKeys
     * @param list<string> $relationshipKeys
     */
    private function assertWriteAllowed(AssistantVersion $version, array $attributeKeys, array $relationshipKeys): void
    {
        if (!AssistantVersionRequest::writeAllowedOn($version->release_state, $attributeKeys, $relationshipKeys)) {
            throw AssistantVersionNotEditableException::forVersion($version);
        }

        if (AssistantReleaseState::DRAFT === $version->release_state) {
            $this->draftService->assertDraftUnlocked($version->assistant_id);
        }
    }
}
