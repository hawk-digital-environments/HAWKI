<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\JsonApi\V1\AssistantVersions\AssistantVersionRequest;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\AssistantDraftService;
use App\Services\Assistant\Events\AssistantUpdatedEvent;
use App\Services\Assistant\Exceptions\AssistantDraftLockedException;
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

    /** The keys a release row accepts: the author's or an org admin's warning. */
    private const RELEASE_WRITABLE = ['warning'];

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

        $draft = $this->draftService->createDraft($request->identity());

        return DataResponse::make($draft)
            ->withQueryParameters($query)
            ->didCreate();
    }

    /**
     * The draft guard, evaluated before the write: a release row takes a
     * warning-only write, any other non-draft row is read-only, and a draft
     * must be unlocked.
     *
     * @param mixed $query
     */
    public function updating(AssistantVersion $version, AssistantVersionRequest $request, $query): ?Response
    {
        $written = $request->writtenAttributeKeys();

        if (AssistantReleaseState::DRAFT !== $version->release_state) {
            if (AssistantReleaseState::RELEASE === $version->release_state && [] === array_diff($written, self::RELEASE_WRITABLE)) {
                return null;
            }

            throw AssistantVersionNotEditableException::forVersion($version);
        }

        if ([] !== array_diff($written, AssistantVersionRequest::contentKeys())) {
            throw AssistantVersionNotEditableException::forVersion($version);
        }

        $this->assertDraftUnlocked($version);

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
        $this->assertDraftUnlocked($version);
    }

    /**
     * @param mixed $request
     */
    public function attachingAiTools(AssistantVersion $version, $request, $query): void
    {
        $this->assertDraftUnlocked($version);
    }

    /**
     * @param mixed $request
     */
    public function detachingAiTools(AssistantVersion $version, $request, $query): void
    {
        $this->assertDraftUnlocked($version);
    }

    /**
     * @param mixed $request
     */
    public function updatingAssistantTags(AssistantVersion $version, $request, $query): void
    {
        $this->assertDraftUnlocked($version);
    }

    /**
     * @param mixed $request
     */
    public function attachingAssistantTags(AssistantVersion $version, $request, $query): void
    {
        $this->assertDraftUnlocked($version);
    }

    /**
     * @param mixed $request
     */
    public function detachingAssistantTags(AssistantVersion $version, $request, $query): void
    {
        $this->assertDraftUnlocked($version);
    }

    private function assertDraftUnlocked(AssistantVersion $version): void
    {
        $reason = $this->assistantRepository->draftLockReason($version->assistant_id);

        if (null !== $reason) {
            throw AssistantDraftLockedException::forReason($reason);
        }
    }
}
