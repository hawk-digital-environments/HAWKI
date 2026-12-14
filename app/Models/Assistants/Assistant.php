<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Models\Organization;
use App\Models\User;
use App\Policies\AssistantPolicy;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property null|\Illuminate\Support\Carbon $created_at
 * @property null|int                        $creator_id
 * @property null|AssistantVersion           $draft
 * @property bool                            $draft_locked
 * @property null|string                     $handle
 * @property int                             $id
 * @property bool                            $is_favorite
 * @property null|string                     $lock_reason
 * @property null|int                        $organization_id
 * @property null|AssistantVersion           $pendingRelease
 * @property null|AssistantVersion           $release
 * @property null|int                        $remixed_assistant_id
 * @property null|int                        $remixed_creator_id
 * @property null|\Illuminate\Support\Carbon $updated_at
 */
#[Table('assistants')]
#[UsePolicy(AssistantPolicy::class)]
class Assistant extends Model
{
    use HasFactory;

    protected $fillable = [
        'handle',
    ];

    /**
     * @return HasOneThrough<AssistantCategory, AssistantVersion, $this>
     */
    public function assistantCategory(): HasOneThrough
    {
        return $this->hasOneThrough(AssistantCategory::class, AssistantVersion::class, 'assistant_id', 'id', 'id', 'category_id')
            ->where('assistant_versions.release_state', AssistantReleaseState::RELEASE->value);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<AssistantVersion, $this>
     */
    public function assistantVersions(): HasMany
    {
        return $this->hasMany(AssistantVersion::class);
    }

    /**
     * @return HasOne<AssistantVersion, $this>
     */
    public function draft(): HasOne
    {
        return $this->hasOne(AssistantVersion::class)
            ->where('release_state', AssistantReleaseState::DRAFT->value)
            // The draft row's `draftLocked` mirrors the derived lock; the
            // counts ride along on every load of this relation.
            ->withCount([
                'lockReviews as lock_review_count',
                'approvedSiblings as approved_row_count',
            ]);
    }

    /**
     * @return HasOne<AssistantVersion, $this>
     */
    public function release(): HasOne
    {
        return $this->hasOne(AssistantVersion::class)
            ->where('release_state', AssistantReleaseState::RELEASE->value);
    }

    /**
     * @return HasOne<AssistantVersion, $this>
     */
    public function pendingRelease(): HasOne
    {
        return $this->hasOne(AssistantVersion::class)
            ->where('release_state', AssistantReleaseState::APPROVED->value);
    }

    /**
     * @return HasMany<AssistantReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(AssistantReview::class);
    }

    /**
     * @return HasMany<AssistantReviewFlag, $this>
     */
    public function reviewFlags(): HasMany
    {
        return $this->hasMany(AssistantReviewFlag::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id')
            ->withoutGlobalScope(self::userAccessScopeKey());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function remix_creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'remixed_creator_id')
            ->withoutGlobalScope(self::userAccessScopeKey());
    }

    /**
     * Whoever may see the assistant may see its (remix) creator, so these
     * relations skip the User `access` scope, which hides users outside one's group chats.
     */
    private static function userAccessScopeKey(): string
    {
        return User::scopeContext()->getFullScopeKey('access');
    }

    /**
     * @return BelongsTo<Assistant, $this>
     */
    public function remixed_assistant(): BelongsTo
    {
        return $this->belongsTo(self::class, 'remixed_assistant_id');
    }

    /**
     * @return HasMany<Assistant, $this>
     */
    public function copies(): HasMany
    {
        return $this->hasMany(self::class, 'remixed_assistant_id');
    }

    /**
     * @return HasMany<AssistantFeedback, $this>
     */
    public function assistantFeedback(): HasMany
    {
        return $this->hasMany(AssistantFeedback::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function favoritedByUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'assistant_favorite_users')
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function sharedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'assistant_shared_users')
            ->withPivot('can_edit')
            ->withTimestamps();
    }

    /**
     * Pivot rows of the share list, for eager-loaded edit-grant checks.
     *
     * @return HasMany<AssistantSharedUser, $this>
     */
    public function sharedUserPivots(): HasMany
    {
        return $this->hasMany(AssistantSharedUser::class);
    }

    /**
     * @return HasMany<AssistantShareLink, $this>
     */
    public function shareLinks(): HasMany
    {
        return $this->hasMany(AssistantShareLink::class);
    }

    /**
     * Resolves only when the schema has eagerly loaded the favoritedByUsers
     * count (aliased as `is_favorite`).
     */
    public function getIsFavoriteAttribute(): bool
    {
        return isset($this->attributes['is_favorite']) && (bool) $this->attributes['is_favorite'];
    }

    /**
     * Resolves only when the lock counts were hydrated (AssistantSchema's
     * indexQuery / loaderFor hooks).
     */
    public function getLockReasonAttribute(): ?string
    {
        if ((int) ($this->attributes['open_review_count'] ?? 0) > 0) {
            return 'review_pending';
        }

        if ((int) ($this->attributes['approved_row_count'] ?? 0) > 0) {
            return 'release_in_preparation';
        }

        return null;
    }

    public function getDraftLockedAttribute(): bool
    {
        return null !== $this->lock_reason;
    }
}
