<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Casts\AsNonBlankText;
use App\Models\Ai\AiTool;
use App\Models\Organization;
use App\Models\User;
use App\Policies\AssistantVersionPolicy;
use App\Services\Assistant\Values\AssistantLockReason;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property bool                            $allow_model_select
 * @property bool                            $allow_remix
 * @property Assistant                       $assistant
 * @property int                             $assistant_id
 * @property null|AssistantCategory          $assistantCategory
 * @property null|list<string>               $capabilities
 * @property null|int                        $category_id
 * @property null|\Carbon\CarbonInterface    $created_at
 * @property string                          $description
 * @property string                          $detail_description
 * @property bool                            $draft_locked
 * @property string                          $greeting
 * @property int                             $id
 * @property int                             $max_tokens
 * @property string                          $model
 * @property string                          $name
 * @property null|\Carbon\CarbonInterface    $published_at
 * @property null|string                     $release_note
 * @property AssistantReleaseStage           $release_stage
 * @property AssistantReleaseState           $release_state
 * @property string                          $system_prompt
 * @property float                           $temp
 * @property float                           $top_p
 * @property null|\Carbon\CarbonInterface    $updated_at
 * @property int                             $version
 * @property null|string                     $warning
 */
#[Table('assistant_versions')]
#[UsePolicy(AssistantVersionPolicy::class)]
class AssistantVersion extends Model
{
    /**
     * The content a row carries: what a clone of the row copies, besides
     * its identity, state and bookkeeping columns.
     */
    public const array CONTENT_ATTRIBUTES = [
        'name',
        'system_prompt',
        'greeting',
        'description',
        'detail_description',
        'allow_remix',
        'category_id',
        'allow_model_select',
        'model',
        'capabilities',
        'max_tokens',
        'temp',
        'top_p',
    ];

    protected $attributes = [
        'release_state' => AssistantReleaseState::DRAFT,
        'release_stage' => AssistantReleaseStage::DRAFT,
        'version' => 0,
        'name' => '',
        'system_prompt' => '',
        'greeting' => '',
        'description' => '',
        'detail_description' => '',
        'allow_remix' => false,
        'allow_model_select' => false,
        'model' => '',
        'max_tokens' => 0,
        'temp' => 0.0,
        'top_p' => 0.0,
    ];

    protected $fillable = [
        'name',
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
        'warning',
    ];

    /**
     * @return BelongsTo<Assistant, $this>
     */
    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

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
        return $this->hasOne(AssistantAvatar::class, 'assistant_version_id');
    }

    /**
     * @return HasMany<AssistantSettingValue, $this>
     */
    public function settingValues(): HasMany
    {
        return $this->hasMany(AssistantSettingValue::class, 'assistant_version_id');
    }

    /**
     * @return HasMany<AssistantUserPrompt, $this>
     */
    public function assistantUserPrompts(): HasMany
    {
        return $this->hasMany(AssistantUserPrompt::class, 'assistant_version_id');
    }

    /**
     * @return BelongsToMany<AssistantTag, $this>
     */
    public function assistantTags(): BelongsToMany
    {
        return $this->belongsToMany(AssistantTag::class, 'assistant_tag', 'assistant_version_id', 'tag_id');
    }

    /**
     * @return BelongsToMany<AiTool, $this>
     */
    public function ai_tools(): BelongsToMany
    {
        return $this->belongsToMany(AiTool::class, 'assistant_tools', 'assistant_version_id', 'ai_tool_id');
    }

    /**
     * @return HasMany<AssistantAttachment, $this>
     */
    public function assistantAttachments(): HasMany
    {
        return $this->hasMany(AssistantAttachment::class, 'assistant_version_id');
    }

    /**
     * @return HasMany<AssistantReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(AssistantReview::class, 'assistant_version_id');
    }

    /**
     * The identity's reviews that lock the draft (open or in progress).
     *
     * @return HasManyThrough<AssistantReview, Assistant, $this>
     */
    public function lockReviews(): HasManyThrough
    {
        return $this->hasManyThrough(AssistantReview::class, Assistant::class, 'id', 'assistant_id', 'assistant_id', 'id')
            ->whereIn('assistant_reviews.status', [
                AssistantReviewStatus::OPEN->value,
                AssistantReviewStatus::IN_PROGRESS->value,
            ]);
    }

    /**
     * The identity's content rows currently in the release pipeline.
     *
     * @return HasMany<self, $this>
     */
    public function approvedSiblings(): HasMany
    {
        return $this->hasMany(self::class, 'assistant_id', 'assistant_id')
            ->where('release_state', AssistantReleaseState::APPROVED->value);
    }

    /**
     * Resolves only when the lock counts were hydrated (the identity's draft
     * relation or the version schema's loaderFor hook).
     */
    public function getDraftLockedAttribute(): bool
    {
        return AssistantReleaseState::DRAFT === $this->release_state
            && null !== AssistantLockReason::fromLockCounts(
                (int) ($this->attributes['lock_review_count'] ?? 0),
                (int) ($this->attributes['approved_row_count'] ?? 0),
            );
    }

    protected function casts(): array
    {
        return [
            'release_state' => AssistantReleaseState::class,
            'release_stage' => AssistantReleaseStage::class,
            'version' => 'integer',
            'max_tokens' => 'integer',
            'temp' => 'float',
            'top_p' => 'float',
            'published_at' => 'datetime',
            'warning' => AsNonBlankText::class,
            'release_note' => AsNonBlankText::class,
            'allow_remix' => 'boolean',
            'allow_model_select' => 'boolean',
            'capabilities' => 'array',
        ];
    }
}
