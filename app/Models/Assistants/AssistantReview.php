<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Casts\AsNonBlankText;
use App\Models\User;
use App\Policies\AssistantReviewPolicy;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property Assistant                       $assistant
 * @property int                             $assistant_id
 * @property null|AssistantVersion           $assistantVersion
 * @property null|int                        $assistant_version_id
 * @property null|\Illuminate\Support\Carbon $created_at
 * @property int                             $id
 * @property null|string                     $message
 * @property null|AssistantReleaseStage      $requested_release_stage
 * @property null|\Carbon\CarbonInterface    $reviewed_at
 * @property null|User                       $reviewer
 * @property null|int                        $reviewer_id
 * @property AssistantReviewStatus           $status
 * @property null|\Carbon\CarbonInterface    $submitted_at
 * @property null|\Carbon\CarbonInterface    $updated_at
 */
#[Table('assistant_reviews')]
#[UsePolicy(AssistantReviewPolicy::class)]
class AssistantReview extends Model
{
    use HasFactory;

    protected $fillable = [
        'message',
    ];

    protected function casts(): array
    {
        return [
            'status' => AssistantReviewStatus::class,
            'requested_release_stage' => AssistantReleaseStage::class,
            'message' => AsNonBlankText::class,
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Assistant, $this>
     */
    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

    /**
     * @return BelongsTo<AssistantVersion, $this>
     */
    public function assistantVersion(): BelongsTo
    {
        return $this->belongsTo(AssistantVersion::class, 'assistant_version_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    /**
     * @return HasMany<AssistantReviewFlag, $this>
     */
    public function createdFlags(): HasMany
    {
        return $this->hasMany(AssistantReviewFlag::class, 'created_review_id');
    }

    /**
     * @return HasMany<AssistantReviewFlag, $this>
     */
    public function resolvedFlags(): HasMany
    {
        return $this->hasMany(AssistantReviewFlag::class, 'resolved_review_id');
    }
}
