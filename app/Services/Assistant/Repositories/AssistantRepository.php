<?php

declare(strict_types=1);

namespace App\Services\Assistant\Repositories;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSharedUser;
use App\Models\Assistants\AssistantShareLink;
use App\Models\Assistants\AssistantVersion;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Exceptions\UnshareableUserException;
use App\Services\Assistant\Values\AssistantLockReason;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use App\Services\Assistant\Values\AssistantShare;
use App\Services\Assistant\Values\AssistantShareGrant;
use App\Services\Storage\Values\StoredFileIdentifier;
use App\Services\System\Database\Eloquent\Repositories\AbstractRepository;
use App\Services\System\Database\Eloquent\Repositories\Attributes\UseModel;
use App\Services\System\Time\CarbonClockInterface;
use App\Services\Users\Repositories\UserRepository;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * @api
 */
#[UseModel(Assistant::class)]
class AssistantRepository extends AbstractRepository
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly CarbonClockInterface $clock,
    ) {
    }

    public function releaseRow(int $assistantId): ?AssistantVersion
    {
        return AssistantVersion::query()
            ->where('assistant_id', $assistantId)
            ->where('release_state', AssistantReleaseState::RELEASE->value)
            ->first();
    }

    public function draftRow(int $assistantId): ?AssistantVersion
    {
        return AssistantVersion::query()
            ->where('assistant_id', $assistantId)
            ->where('release_state', AssistantReleaseState::DRAFT->value)
            ->first();
    }

    public function approvedRow(int $assistantId): ?AssistantVersion
    {
        return AssistantVersion::query()
            ->where('assistant_id', $assistantId)
            ->where('release_state', AssistantReleaseState::APPROVED->value)
            ->first();
    }

    public function findVersionRow(int $versionId): ?AssistantVersion
    {
        return AssistantVersion::query()->with('assistant')->find($versionId);
    }

    /**
     * Derived draft lock: set while an open/in_progress review or an approved
     * row in the release pipeline sits on the identity.
     */
    public function draftLockReason(int $assistantId): ?AssistantLockReason
    {
        $reviewPending = AssistantReview::query()
            ->where('assistant_id', $assistantId)
            ->whereIn('status', [
                AssistantReviewStatus::OPEN->value,
                AssistantReviewStatus::IN_PROGRESS->value,
            ])
            ->exists();

        if ($reviewPending) {
            return AssistantLockReason::REVIEW_PENDING;
        }

        $approvedExists = AssistantVersion::query()
            ->where('assistant_id', $assistantId)
            ->where('release_state', AssistantReleaseState::APPROVED->value)
            ->exists();

        return $approvedExists ? AssistantLockReason::RELEASE_IN_PREPARATION : null;
    }

    public function maxVersion(int $assistantId): int
    {
        return (int) (AssistantVersion::query()
            ->where('assistant_id', $assistantId)
            ->max('version') ?? 0);
    }

    /**
     * @param list<AssistantReleaseState> $states
     */
    public function syncVersion(int $assistantId, int $version, array $states): void
    {
        AssistantVersion::query()
            ->where('assistant_id', $assistantId)
            ->whereIn('release_state', array_map(static fn (AssistantReleaseState $s): string => $s->value, $states))
            ->update(['version' => $version]);
    }

    /**
     * Why the identity's handle cannot change, or `null` while the assistant
     * drafts: a pending review, a release in preparation, or — for good — a
     * release row.
     */
    public function handleLockReason(int $assistantId): ?AssistantLockReason
    {
        return $this->draftLockReason($assistantId)
            ?? (null !== $this->releaseRow($assistantId) ? AssistantLockReason::RELEASED : null);
    }

    /**
     * The count constraints that hydrate the derived draft lock on the
     * identity's rows ({@see AssistantLockReason::fromLockCounts()}).
     *
     * @return array<string, callable(\Illuminate\Database\Eloquent\Builder): \Illuminate\Database\Eloquent\Builder>
     */
    public function draftLockCountConstraints(): array
    {
        return [
            'reviews as open_review_count' => static fn ($q): Builder => $q->whereIn(
                'status',
                [
                    AssistantReviewStatus::OPEN->value,
                    AssistantReviewStatus::IN_PROGRESS->value,
                ],
            ),
            'assistantVersions as approved_row_count' => static fn ($q): Builder => $q->where(
                'release_state',
                AssistantReleaseState::APPROVED->value,
            ),
        ];
    }

    public function filterByAssistantCategory(Builder $query, array $categoryIds): Builder
    {
        return $query->whereHas('assistantCategory', static fn ($q): Builder => $q->whereIn(
            'assistant_categories.id',
            $categoryIds,
        ));
    }

    public function filterByCategoryText(Builder $query, string $text): Builder
    {
        return $query->whereHas('assistantCategory', static function ($q) use ($text): void {
            $q->where('text', $text);
        });
    }

    public function filterByName(Builder $query, string $name): Builder
    {
        $needle = '%' . mb_strtolower($name) . '%';

        return $query->whereHas('assistantVersions', static function ($q) use ($needle): void {
            $q->whereRaw('LOWER(name) LIKE ?', [$needle]);
        });
    }

    /**
     * Identities with a draft row and no release row (or the complement).
     */
    public function filterByDraftOnly(Builder $query, bool $draftOnly): Builder
    {
        return $draftOnly
            ? $query->whereHas('draft')->whereDoesntHave('release')
            : $query->whereHas('release');
    }

    /**
     * Identities whose release row sits in one of the given stages.
     *
     * @param list<AssistantReleaseStage> $stages
     */
    public function filterByReleaseStage(Builder $query, array $stages): Builder
    {
        return $query->whereHas('release', static fn ($q): Builder => $q->whereIn(
            'release_stage',
            array_map(static fn (AssistantReleaseStage $stage): string => $stage->value, $stages),
        ));
    }

    /**
     * Identities that own a review in one of the given statuses.
     *
     * @param list<AssistantReviewStatus> $statuses
     */
    public function filterByReviewStatus(Builder $query, array $statuses): Builder
    {
        $values = array_map(static fn (AssistantReviewStatus $status): string => $status->value, $statuses);

        // Reviews are append-only history: the tab a card sits on is the
        // verdict its pill shows, i.e. the one on the newest row.
        return $query->whereExists(static function ($latest) use ($values): void {
            $latest->selectRaw('1')
                ->from('assistant_reviews as newest_review')
                ->whereColumn('newest_review.assistant_id', 'assistants.id')
                ->whereRaw('newest_review.id = (select max(resubmitted.id) from assistant_reviews resubmitted where resubmitted.assistant_id = assistants.id)')
                ->whereIn('newest_review.status', $values);
        });
    }

    /**
     * Identities whose release row uses a model that is (not) offered any more.
     *
     * @param list<string> $offeredModelIds
     */
    public function filterByModelAvailable(Builder $query, bool $available, array $offeredModelIds): Builder
    {
        return $query->whereHas('release', static fn ($q): Builder => $available
            ? $q->whereIn('model', $offeredModelIds)
            : $q->whereNotIn('model', $offeredModelIds));
    }

    public function filterVisibleForUser(Builder $query, User $user): Builder
    {
        return $query->where(static function ($q) use ($user): void {
            $q->whereHas('release', static function ($rq): void {
                $rq->whereIn('release_stage', AssistantReleaseStage::publiclyVisibleValues());
            })
                ->orWhere('creator_id', $user->id)
                ->orWhereHas('sharedUsers', static fn ($sq) => $sq->where('user_id', $user->id))
                ->orWhereHas('organization', static function ($orgQuery) use ($user): void {
                    $orgQuery->whereHas('users', static function ($userQuery) use ($user): void {
                        $userQuery->where('users.id', $user->id)
                            ->where('organization_user.role', 'admin');
                    });
                });
        });
    }

    public function isVisibleTo(Assistant $assistant, User $user): bool
    {
        $release = $assistant->relationLoaded('release')
            ? $assistant->release
            : $this->releaseRow($assistant->id);

        if (null !== $release && \in_array($release->release_stage, AssistantReleaseStage::publiclyVisibleCases(), true)) {
            return true;
        }

        if ($assistant->creator_id === $user->id) {
            return true;
        }

        if ($this->isAdminOf($user, $assistant->organization_id)) {
            return true;
        }

        return $assistant->sharedUsers()
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Assistants another user shared with the given one (the `sharedUsers`
     * pivot), independent of their release stage.
     */
    public function filterSharedWithUser(Builder $query, User $user): Builder
    {
        return $query->whereHas('sharedUsers', static fn ($q) => $q->where('user_id', $user->id));
    }

    /**
     * Is the user an administrator of the given organization?
     */
    public function isAdminOf(User $user, null|int|Organization $organization): bool
    {
        $organizationId = $organization instanceof Organization ? $organization->id : $organization;

        if (null === $organizationId) {
            return false;
        }

        return $user->organizations()
            ->wherePivot('role', 'admin')
            ->where('organizations.id', $organizationId)
            ->exists();
    }

    /**
     * "Privileged" tier (M): the assistant's creator, an admin of the
     * assistant's organization, or a user the assistant is shared with under
     * the edit grant. Used for sensitive relationships (assistant_tags,
     * assistant_feedback, assistant_review, assistant_setting_values,
     * ai_tools) and the `capabilities` attribute.
     */
    public function isPrivileged(User $user, Assistant $assistant): bool
    {
        if ($assistant->creator_id === $user->id) {
            return true;
        }

        if ($this->isAdminOf($user, $assistant->organization_id)) {
            return true;
        }

        return $this->canEditViaShare($user, $assistant);
    }

    /**
     * Query scope equivalent of the privileged tier, for scoping collections of
     * assistants (or child resources via whereHas('assistant', ...)) to those the
     * user may manage: assistants they created, that belong to an organization
     * they administer, or that are shared with them under the edit grant.
     */
    public function filterPrivilegedForUser(Builder $query, User $user): Builder
    {
        return $query->where(static function (Builder $q) use ($user): void {
            $q->where('creator_id', $user->id)
                ->orWhereHas('organization', static function (Builder $orgQuery) use ($user): void {
                    $orgQuery->whereHas('users', static function (Builder $userQuery) use ($user): void {
                        $userQuery->where('users.id', $user->id)
                            ->where('organization_user.role', 'admin');
                    });
                })
                ->orWhereHas('sharedUsers', static function (Builder $shareQuery) use ($user): void {
                    $shareQuery->where('user_id', $user->id)
                        ->where('assistant_shared_users.can_edit', true);
                });
        });
    }

    /**
     * Whether the assistant is shared with the user under the edit grant.
     * Uses the schema-eager-loaded pivots when present, else one exists()
     * query (see AssistantSchema::with()).
     */
    public function canEditViaShare(User $user, Assistant $assistant): bool
    {
        if ($assistant->relationLoaded('sharedUserPivots')) {
            return $assistant->sharedUserPivots->contains(
                static fn (AssistantSharedUser $pivot): bool => $pivot->user_id === $user->id && $pivot->can_edit,
            );
        }

        return $assistant->sharedUsers()
            ->where('user_id', $user->id)
            ->where('assistant_shared_users.can_edit', true)
            ->exists();
    }

    /**
     * The assistant's current share list, newest share first.
     *
     * Deliberately without the User model's global scopes: the `access`
     * scope would hide freshly shared strangers from the very list that
     * shared them.
     *
     * @return list<AssistantShare>
     */
    public function listShares(Assistant $assistant): array
    {
        return $assistant->sharedUsers()
            ->withoutGlobalScopes()
            ->orderByPivot('created_at', 'desc')
            ->orderByPivot('user_id')
            ->get()
            ->map(static fn (User $user) => new AssistantShare(
                userId: $user->id,
                displayName: $user->name ?: $user->username,
                username: $user->username,
                canEdit: (bool) ($user->getRelation('pivot')->can_edit ?? false),
                avatar: StoredFileIdentifier::tryFromUserAvatar($user)?->__toString(),
            ))
            ->all();
    }

    /**
     * Replaces the assistant's share list with the given set — attach new,
     * update changed `can_edit` flags, detach absent. Returns the resulting
     * list so callers need no follow-up fetch.
     *
     * @param list<AssistantShareGrant> $shares
     * @return list<AssistantShare>
     * @throws UnshareableUserException when a target cannot be shared with
     */
    public function syncShares(Assistant $assistant, array $shares): array
    {
        $pivotData = [];
        foreach ($shares as $share) {
            $pivotData[$share->userId] = ['can_edit' => $share->canEdit];
        }

        $this->assertShareableTargets($assistant, array_keys($pivotData));

        $assistant->sharedUsers()->sync($pivotData);

        return $this->listShares($assistant);
    }

    /**
     * Adds one user to the share list, as a share link redemption does. An
     * existing grant is only ever widened, never narrowed; the creator is a no-op.
     *
     * @throws UnshareableUserException when the user cannot be shared with
     */
    public function grantShare(Assistant $assistant, int $userId, bool $canEdit): void
    {
        if ($assistant->creator_id === $userId) {
            return;
        }

        $this->assertShareableTargets($assistant, [$userId]);

        $pivot = AssistantSharedUser::query()->firstOrNew([
            'assistant_id' => $assistant->id,
            'user_id' => $userId,
        ]);
        $pivot->can_edit = $pivot->can_edit || $canEdit;
        $pivot->save();
    }

    /**
     * Stores a new share link and returns its plain token; only the hash is persisted.
     */
    public function createShareLink(Assistant $assistant, User $creator, bool $canEdit, CarbonInterface $expiresAt): string
    {
        $token = Str::random(48);

        AssistantShareLink::query()->create([
            'assistant_id' => $assistant->id,
            'created_by' => $creator->id,
            'token_hash' => self::hashShareToken($token),
            'can_edit' => $canEdit,
            'expires_at' => $expiresAt,
        ]);

        return $token;
    }

    public function findRedeemableShareLink(string $token): ?AssistantShareLink
    {
        return AssistantShareLink::query()
            ->with('assistant')
            ->where('token_hash', self::hashShareToken($token))
            ->where('expires_at', '>', $this->clock->now())
            ->first();
    }

    /**
     * Deletes every share link of the assistant. Plain tokens are never
     * stored, so revocation is all-or-nothing — one action kills all links
     * minted so far, whatever grant they carry.
     */
    public function invalidateShareLinks(Assistant $assistant): int
    {
        return AssistantShareLink::query()
            ->where('assistant_id', $assistant->id)
            ->delete();
    }

    private static function hashShareToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Every target must be a real human user (not removed, not a system/app
     * account) and not the creator, who already owns the assistant.
     *
     * @param list<int> $userIds
     */
    private function assertShareableTargets(Assistant $assistant, array $userIds): void
    {
        if ([] === $userIds) {
            return;
        }

        $validIds = $this->users->findShareableIds($userIds);

        $invalid = array_values(array_diff($userIds, $validIds));
        if (\in_array($assistant->creator_id, $userIds, true)) {
            $invalid[] = $assistant->creator_id;
        }

        if ([] !== $invalid) {
            throw UnshareableUserException::forIds($invalid);
        }
    }

    /**
     * Creates a remix clone: a fresh identity plus its draft row cloned from
     * the source's release row (knowledge files are not remixed).
     */
    public function clone(Assistant $source, int $creatorId, ?int $organizationId = null): Assistant
    {
        $sourceRelease = $this->releaseRow($source->id);

        $clone = (new Assistant())->forceFill([
            'creator_id' => $creatorId,
            'remixed_creator_id' => $source->creator_id,
            'remixed_assistant_id' => $source->id,
            'organization_id' => $organizationId,
        ]);
        $clone->save();

        if (null !== $sourceRelease) {
            $draft = (new AssistantVersion())->forceFill([
                'assistant_id' => $clone->id,
                'release_state' => AssistantReleaseState::DRAFT,
                'release_stage' => AssistantReleaseStage::DRAFT,
                'version' => 0,
                'name' => $sourceRelease->name,
                'description' => $sourceRelease->description,
                'system_prompt' => $sourceRelease->system_prompt,
                'greeting' => $sourceRelease->greeting,
                'allow_remix' => $sourceRelease->allow_remix,
                'allow_model_select' => $sourceRelease->allow_model_select,
                'max_tokens' => $sourceRelease->max_tokens,
                'temp' => $sourceRelease->temp,
                'top_p' => $sourceRelease->top_p,
                'model' => $sourceRelease->model,
                'detail_description' => $sourceRelease->detail_description,
                'category_id' => $sourceRelease->category_id,
            ]);
            $draft->save();

            foreach ($sourceRelease->settingValues()->get() as $value) {
                $draft->settingValues()->create([
                    'setting_id' => $value->setting_id,
                    'value' => $value->value,
                ]);
            }
        }

        return $clone;
    }

    /**
     * @param list<int> $toolIds
     *
     * @return array<string, mixed>
     */
    public function syncTools(AssistantVersion $version, array $toolIds): array
    {
        return $version->ai_tools()->sync($toolIds);
    }

    public function copyCapabilities(AssistantVersion $target, AssistantVersion $source): void
    {
        $target->capabilities = $source->capabilities;
        $target->save();
    }

    public function setReleaseStage(AssistantVersion $version, AssistantReleaseStage $stage): bool
    {
        if ($version->release_stage === $stage) {
            return false;
        }

        $version->release_stage = $stage;
        $version->save();

        return true;
    }

    public function loadRelations(Assistant $assistant, array $relations): Assistant
    {
        return $assistant->load($relations);
    }

    /**
     * Re-fetch the assistant by key under a row lock, for decisions made
     * inside the caller's transaction. Null when the row vanished between
     * the caller's fetch and this lock (a lost race).
     */
    public function lockForUpdate(Assistant $assistant): ?Assistant
    {
        return $this->getQuery()->whereKey($assistant->getKey())->lockForUpdate()->first();
    }

    public function findOneByHandle(string $handle): ?Assistant
    {
        return $this->getQuery()->where('handle', $handle)->first();
    }

    /**
     * Which of the given handles already exist, in the order they were
     * asked for. Deliberately not visibility-scoped: the callers ask about
     * the handle namespace's global uniqueness, and the answer discloses
     * existence only — the same disclosure a rejected create with a taken
     * handle already makes.
     *
     * @param list<string> $handles
     * @return list<string>
     */
    public function findExistingHandles(array $handles): array
    {
        $existing = $this->getQuery()
            ->whereIn('handle', $handles)
            ->pluck('handle')
            ->all();

        return array_values(array_intersect($handles, $existing));
    }

    /**
     * Deletes a creator's draft and private assistants, including ones with
     * a pending publication request — the current stage decides, not the
     * requested one. Public assistants (organizational/federated) are kept.
     *
     * Deletes row by row through the model so the deleting observer fires per
     * assistant and cleans up the stored attachment files ({@see \App\Services\Assistant\Observers\AssistantObserver::deleting()});
     * a bulk delete would skip those model events and orphan the files.
     *
     * @return int The number of assistants deleted.
     */
    public function deleteNonPublicForCreator(User $user): int
    {
        $assistants = $this->getQuery()
            ->where('creator_id', $user->id)
            ->whereDoesntHave('release', static function (Builder $q): void {
                $q->whereIn('release_stage', AssistantReleaseStage::publiclyVisibleValues());
            })
            ->get();

        $assistants->each(static fn (Assistant $assistant) => $assistant->delete());

        return $assistants->count();
    }

    /**
     * Detaches a user's pivot rows on assistants they did not create
     * (favorites and shares received from others). User removal is
     * soft, so the FK cascades never fire — without this the pivots
     * would linger invisibly forever.
     */
    public function detachPivotsForUser(User $user): void
    {
        $user->favoriteAssistants()->detach();
        $user->sharedAssistants()->detach();
    }

    public function filterByIsFavorite(Builder $query, User $user, bool $isFavorite): Builder
    {
        $method = $isFavorite ? 'whereHas' : 'whereDoesntHave';

        return $query->{$method}('favoritedByUsers', static fn ($q) => $q->where('user_id', $user->id));
    }

    public function setFavorite(Assistant $assistant, User $user, bool $isFavorite): void
    {
        if ($isFavorite) {
            $user->favoriteAssistants()->syncWithoutDetaching([$assistant->id]);
        } else {
            $user->favoriteAssistants()->detach($assistant->id);
        }
    }
}
