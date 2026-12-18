<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\AddFavoriteAssistantRequest;
use App\Http\Requests\Assistant\AssistantHandlesRequest;
use App\Http\Requests\Assistant\CreateShareLinkAssistantRequest;
use App\Http\Requests\Assistant\DeleteAssistantAttachmentRequest;
use App\Http\Requests\Assistant\InvalidateShareLinkAssistantRequest;
use App\Http\Requests\Assistant\ListSharesAssistantRequest;
use App\Http\Requests\Assistant\RedeemShareLinkAssistantRequest;
use App\Http\Requests\Assistant\RemixAssistantRequest;
use App\Http\Requests\Assistant\RemoveFavoriteAssistantRequest;
use App\Http\Requests\Assistant\SyncSharesAssistantRequest;
use App\Http\Requests\Assistant\UploadAssistantAttachmentRequest;
use App\Http\Requests\Assistant\AbortReleaseAssistantRequest;
use App\Http\Requests\Assistant\UnpublishAssistantRequest;
use App\JsonApi\V1\Assistants\AssistantQuery;
use App\JsonApi\V1\Assistants\AssistantRequest;
use App\JsonApi\V1\Assistants\ReleaseAssistantRequest;
use App\Models\Assistants\Assistant;
use App\Policies\AssistantPolicy;
use App\Policies\Traits\AuthorizesSensitiveIncludesTrait;
use App\Services\Assistant\AssistantDraftService;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Exceptions\AssistantHandleLockedException;
use App\Services\Assistant\Events\AssistantCreatedEvent;
use App\Services\Assistant\Events\AssistantUpdatedEvent;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantShare;
use App\Services\Storage\Values\FileReference;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LaravelJsonApi\Contracts\Routing\Route;
use LaravelJsonApi\Contracts\Store\Store as StoreContract;
use LaravelJsonApi\Core\Responses\DataResponse;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;
use LaravelJsonApi\Laravel\Http\Requests\ResourceQuery;
use Symfony\Component\HttpFoundation\Response;

class AssistantController extends Controller
{
    use Actions\AttachRelationship;
    use Actions\Destroy;
    use Actions\DetachRelationship;
    use Actions\FetchMany;
    use Actions\FetchOne;
    use Actions\FetchRelated;
    use Actions\FetchRelationship;
    use Actions\Store;
    use Actions\Update;
    use Actions\UpdateRelationship;
    use AuthorizesSensitiveIncludesTrait;

    public function __construct(
        private readonly AssistantService $assistantService,
        private readonly AssistantDraftService $draftService,
        private readonly AssistantRepository $assistantRepository,
        private readonly \Illuminate\Contracts\Events\Dispatcher $events,
    ) {
    }

    /**
     * A new identity is born with its empty draft row — the builder's
     * editable surface — and announces itself.
     */
    public function created(Assistant $assistant, AssistantRequest $request, AssistantQuery $query): void
    {
        $this->draftService->createEmpty($assistant);

        // The framework loaded the include paths before this hook ran; the
        // draft row did not exist yet.
        $assistant->unsetRelation('draft')->load('draft');

        $this->events->dispatch(new AssistantCreatedEvent($assistant));
    }

    /**
     * The handle is writable while the assistant drafts. From the moment a
     * release is initiated it is frozen: the write is rejected with the cause
     * (`review_pending`, `release_in_preparation`, `released`) before
     * anything is validated or written.
     */
    public function updating(Assistant $assistant, AssistantRequest $request, $query): void
    {
        if (!\in_array('handle', $request->writtenAttributeKeys(), true)) {
            return;
        }

        $reason = $this->assistantRepository->handleLockReason((int) $assistant->getKey());

        if (null !== $reason) {
            throw AssistantHandleLockedException::forReason($reason);
        }
    }

    /**
     * Gate sensitive relationship include paths on the show endpoint. The
     * framework only authorises dedicated related/relationship URLs, not the
     * ?include query parameter, so a viewer who can `view` the assistant
     * would otherwise receive privileged children inline.
     *
     * `is_favorite` is hydrated centrally by the schema's `loaderFor` hook
     * and needs no controller-side work on this path.
     */
    public function read(Assistant $assistant, Request $request): void
    {
        $paths = collect(explode(',', (string) $request->query('include', '')))
            ->filter()
            ->values()
            ->all();

        foreach ($paths as $path) {
            $this->authorizeIncludePath($assistant, explode('.', $path));
        }
    }

    /**
     * Every sensitive segment of one include path: the root against the
     * identity, and the segment below a content row against that row.
     *
     * @param list<string> $segments
     */
    private function authorizeIncludePath(Assistant $assistant, array $segments): void
    {
        $this->authorizeSensitiveIncludes($assistant, [$segments[0]]);

        $rowRelation = AssistantPolicy::CONTENT_ROW_RELATIONS[$segments[0]] ?? null;

        if (null === $rowRelation || \count($segments) < 2) {
            return;
        }

        $row = $assistant->{$rowRelation};

        if (null !== $row) {
            $this->authorizeSensitiveIncludes($row, [$segments[1]]);
        }
    }

    /**
     * Remix an assisant for another user.
     * Sensitive fields are not remixed to the new assistant.
     *
     * @return DataResponse
     */
    public function remix(
        RemixAssistantRequest $request,
        Route $route,
        StoreContract $store,
        Assistant $assistant,
    ): Responsable {
        $remixed = $this->assistantService->remix($assistant, $request->user(), $request->organizationId());

        return $this->refetchedResponse($route, $store, $remixed)->didCreate();
    }

    /**
     * Request a release: a public target opens a review, a private target
     * starts the release pipeline. The response refetches the identity and
     * links the outcome in `meta`.
     *
     * @return DataResponse
     */
    public function release(
        ReleaseAssistantRequest $request,
        Route $route,
        StoreContract $store,
        Assistant $assistant,
    ): Responsable {
        $target = $request->releaseStage();

        $assistant = $this->assistantService->release($assistant, $target, $request->note(), $request->user());

        $meta = $target->isPublic()
            ? ['review' => ['type' => 'assistant-reviews', 'id' => (string) $assistant->reviews()->latest('id')->value('id')]]
            : ['pending_release' => ['type' => 'assistant-versions', 'id' => (string) $this->assistantRepository->approvedRow($assistant->id)?->getKey()]];

        return $this->refetchedResponse($route, $store, $assistant)->withMeta($meta);
    }

    /**
     * Org-admin demotion: the release row's stage drops to private; content,
     * draft, and review rows stay untouched.
     *
     * @return DataResponse
     */
    public function unpublish(
        UnpublishAssistantRequest $request,
        Route $route,
        StoreContract $store,
        Assistant $assistant,
    ): Responsable {
        $this->assistantService->unpublish($assistant, $request->note());

        return $this->refetchedResponse($route, $store, $assistant);
    }

    /**
     * Author or org admin: stop a private release in preparation.
     *
     * @return DataResponse
     */
    public function abortRelease(
        AbortReleaseAssistantRequest $request,
        Route $route,
        StoreContract $store,
        Assistant $assistant,
    ): Responsable {
        $this->assistantService->abortRelease($assistant, $request->user());

        return $this->refetchedResponse($route, $store, $assistant);
    }

    /**
     * The `actions/handles` query: which of the given handles already
     * exist (see {@see AssistantHandlesRequest}). Existence is global —
     * handles are unique regardless of visibility — and the answer carries
     * the handles only, never the assistants behind them.
     */
    public function handles(
        AssistantHandlesRequest $request,
        AssistantRepository $repository,
    ): JsonResponse {
        return response()->json(['data' => $repository->findExistingHandles($request->handles())]);
    }

    /**
     * The assistant's current share list (`actions/share`), creator-only.
     */
    public function listShares(
        ListSharesAssistantRequest $request,
        Assistant $assistant,
    ): JsonResponse {
        return $this->shareDocument($this->assistantService->listShares($assistant));
    }

    /**
     * Replaces the share list with the request's set — attach new, update
     * edit grants, detach absent — and answers with the resulting list, so
     * the client needs no follow-up fetch.
     */
    public function syncShares(
        SyncSharesAssistantRequest $request,
        Assistant $assistant,
    ): JsonResponse {
        return $this->shareDocument($this->assistantService->syncShares($assistant, $request->shares()));
    }

    /**
     * Mints a new share link (`actions/share-link`), creator-only. The plain
     * token is answered exactly once; the client builds the URL from it.
     */
    public function createShareLink(
        CreateShareLinkAssistantRequest $request,
        Assistant $assistant,
    ): JsonResponse {
        $link = $this->assistantService->createShareLink($assistant, $request->user(), $request->canEdit());

        return response()->json(['data' => $link->toArray()]);
    }

    /**
     * Revokes every outstanding share link of the assistant (`DELETE
     * actions/share-link`), creator-only. Tokens already sent stop working
     * immediately; minting a fresh link is unaffected.
     */
    public function invalidateShareLink(
        InvalidateShareLinkAssistantRequest $request,
        Assistant $assistant,
    ): Response {
        $this->assistantService->invalidateShareLink($assistant);

        return response()->noContent();
    }

    /**
     * Redeems a share link (`actions/redeem-share-link`): adds the caller to
     * the link's assistant like a share would, then answers with the assistant.
     */
    public function redeemShareLink(
        RedeemShareLinkAssistantRequest $request,
        Route $route,
        StoreContract $store,
    ): Responsable {
        $assistant = $this->assistantService->redeemShareLink($request->user(), $request->token());

        return $this->refetchedResponse($route, $store, $assistant);
    }

    /**
     * Renders shares as a JSON:API relationship document: linkage `meta`
     * carries the per-member edit grant, `included` carries the user stubs.
     *
     * @param list<AssistantShare> $shares
     */
    private function shareDocument(array $shares): JsonResponse
    {
        return response()->json([
            'data' => array_map(static fn (AssistantShare $share): array => [
                'type' => 'users',
                'id' => (string) $share->userId,
                'meta' => ['can_edit' => $share->canEdit],
            ], $shares),
            'included' => array_map(static fn (AssistantShare $share): array => [
                'type' => 'users',
                'id' => (string) $share->userId,
                'attributes' => [
                    'display_name' => $share->displayName,
                    'username' => $share->username,
                    'avatar' => $share->avatar,
                ],
            ], $shares),
        ]);
    }

    /**
     * Set favorited assistant for user.
     */
    public function addFavorite(
        AddFavoriteAssistantRequest $request,
        Route $route,
        StoreContract $store,
        Assistant $assistant,
    ): Responsable {
        $this->assistantService->setFavorite($assistant, $request->user(), isFavorite: true);

        return $this->refetchedResponse($route, $store, $assistant);
    }

    /**
     * Unset favorited assitant for user.
     */
    public function removeFavorite(
        RemoveFavoriteAssistantRequest $request,
        Route $route,
        StoreContract $store,
        Assistant $assistant,
    ): Responsable {
        $this->assistantService->setFavorite($assistant, $request->user(), isFavorite: false);

        return $this->refetchedResponse($route, $store, $assistant);
    }

    /**
     * Upload a knowledge file for the assistant's draft row. The file content
     * is extracted with the fileconverter and stored permanently; it is linked
     * to the draft row via the assistant_attachments table, and its extracted
     * text is injected into the composed system prompt by
     * AssistantPromptComposer.
     */
    public function uploadAttachment(
        UploadAssistantAttachmentRequest $request,
        Route $route,
        StoreContract $store,
        Assistant $assistant,
    ): Responsable|Response {
        $this->assistantService->uploadAttachment(
            FileReference::fromUploadedFile($request->uploadedFile()),
            $assistant,
            $request->user(),
        );

        $this->recordAttachmentUpdate($assistant);

        return $this->refetchedResponse($route, $store, $assistant);
    }

    /**
     * Delete a knowledge file (and its underlying stored file) from the
     * draft row.
     *
     * @return DataResponse
     */
    public function deleteAttachment(
        DeleteAssistantAttachmentRequest $request,
        Route $route,
        StoreContract $store,
        Assistant $assistant,
    ): Responsable|Response {
        $this->assistantService->deleteAttachment($assistant, $request->fileId());

        $this->recordAttachmentUpdate($assistant);

        return $this->refetchedResponse($route, $store, $assistant);
    }

    /**
     * Re-fetch the assistant through the JSON:API store so the schema's
     * `loaderFor` hook fires (per-user `is_favorite`, include paths, etc.) and
     * the model is serialised through the same pipeline as the framework's
     * FetchOne/Store/Update actions. Avoids the `DataResponse::make($model)`
     * pattern on an un-hydrated model that bypasses every schema hook.
     */
    private function refetchedResponse(Route $route, StoreContract $store, Assistant $assistant): DataResponse
    {
        $query = ResourceQuery::queryOne($route->resourceType());

        $assistant = $store->queryOne($route->resourceType(), $assistant)
            ->withQuery($query)
            ->first();

        return DataResponse::make($assistant)->withQueryParameters($query);
    }

    private function recordAttachmentUpdate(Assistant $assistant): void
    {
        $draft = $this->assistantRepository->draftRow($assistant->id);

        if (null !== $draft) {
            $this->events->dispatch(new AssistantUpdatedEvent($draft, ['assistant_attachments']));
        }
    }
}
