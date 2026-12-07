<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Models\Ai\AiTool;
use App\Models\Organization;
use App\Models\User;
use App\Policies\AssistantPolicy;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property bool                            $allow_model_select
 * @property bool                            $allow_remix
 * @property null|int                        $category_id
 * @property null|\Illuminate\Support\Carbon $created_at
 * @property null|int                        $creator_id
 * @property string                          $description
 * @property string                          $detail_description
 * @property string                          $greeting
 * @property null|string                     $handle
 * @property int                             $id
 * @property bool                            $is_favorite
 * @property int                             $max_tokens
 * @property string                          $model
 * @property string                          $name
 * @property null|int                        $organization_id
 * @property null|list<string>               $capabilities
 * @property AssistantReleaseStage           $release_stage
 * @property null|int                        $remixed_assistant_id
 * @property null|int                        $remixed_creator_id
 * @property null|AssistantReleaseStage      $requested_release_stage
 * @property string                          $system_prompt
 * @property float                           $temp
 * @property float                           $top_p
 * @property null|\Illuminate\Support\Carbon $updated_at
 */
#[Table('assistants')]
#[UsePolicy(AssistantPolicy::class)]
class Assistant extends Model
{
    use HasFactory;
    protected $attributes = [
        'name' => '',
        'system_prompt' => '',
        'greeting' => '',
        'description' => '',
        'detail_description' => '',
        'allow_remix' => false,
        'allow_model_select' => false,
        'release_stage' => AssistantReleaseStage::DRAFT,
        'model' => '',
        'max_tokens' => 0,
        'temp' => 0.0,
        'top_p' => 0.0,
    ];
    protected $fillable = [
        'name',
        'handle',
        'system_prompt',
        'greeting',
        'description',
        'detail_description',
        'allow_remix',
        'allow_model_select',
        'category_id',
        'model',
        'capabilities',
        'max_tokens',
        'temp',
        'top_p',
    ];

    /**
     * @return BelongsTo<AssistantCategory, $this>
     */
    public function assistantCategory(): BelongsTo
    {
        return $this->belongsTo(AssistantCategory::class, 'category_id');
    }

    /**
     * @return HasOne<AssistantAvatar, $this>
     */
    public function assistantAvatar(): HasOne
    {
        return $this->hasOne(AssistantAvatar::class);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<AssistantSettingValue, $this>
     */
    public function settingValues(): HasMany
    {
        return $this->hasMany(AssistantSettingValue::class);
    }

    /**
     * @return HasMany<AssistantUserPrompt, $this>
     */
    public function assistantUserPrompts(): HasMany
    {
        return $this->hasMany(AssistantUserPrompt::class);
    }

    /**
     * @return HasMany<AssistantVersion, $this>
     */
    public function assistantVersions(): HasMany
    {
        return $this->hasMany(AssistantVersion::class);
    }

    /**
     * @return BelongsToMany<AssistantTag, $this>
     */
    public function assistantTags(): BelongsToMany
    {
        return $this->belongsToMany(AssistantTag::class, 'assistant_tag', 'assistant_id', 'tag_id');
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
     * @return BelongsToMany<AiTool, $this>
     */
    public function ai_tools(): BelongsToMany
    {
        return $this->belongsToMany(AiTool::class, 'assistant_tools');
    }

    /**
     * @return HasMany<AssistantFeedback, $this>
     */
    public function assistantFeedback(): HasMany
    {
        return $this->hasMany(AssistantFeedback::class);
    }

    /**
     * @return HasMany<AssistantAttachment, $this>
     */
    public function assistantAttachments(): HasMany
    {
        return $this->hasMany(AssistantAttachment::class);
    }

    /**
     * @return HasOne<AssistantReview, $this>
     */
    public function assistantReview(): HasOne
    {
        return $this->hasOne(AssistantReview::class);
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
     * Pivot rows of the share list, for eager-loaded edit-grant checks
     * (see AssistantSchema::with()).
     *
     * @return HasMany<AssistantSharedUser, $this>
     */
    public function sharedUserPivots(): HasMany
    {
        return $this->hasMany(AssistantSharedUser::class);
    }

    /**
     * Resolves only when the schema has eagerly loaded the favoritedByUsers
     * count (aliased as `is_favorite`); see AssistantSchema::indexQuery /
     * showQuery. Performing a per-row DB query here is forbidden (model is a
     * data descriptor only).
     */
    public function getIsFavoriteAttribute(): bool
    {
        return isset($this->attributes['is_favorite']) && (bool) $this->attributes['is_favorite'];
    }

    protected function casts(): array
    {
        return [
            'allow_remix' => 'boolean',
            'allow_model_select' => 'boolean',
            'capabilities' => 'array',
            'release_stage' => AssistantReleaseStage::class,
            'requested_release_stage' => AssistantReleaseStage::class,
        ];
    }
}
