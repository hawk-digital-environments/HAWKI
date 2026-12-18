<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property Assistant                       $assistant
 * @property int                             $assistant_id
 * @property null|\Illuminate\Support\Carbon $created_at
 * @property AssistantReview                 $createdReview
 * @property int                             $created_review_id
 * @property string                          $field
 * @property int                             $id
 * @property string                          $message
 * @property null|AssistantReview            $resolvedReview
 * @property null|int                        $resolved_review_id
 * @property null|\Illuminate\Support\Carbon $updated_at
 * @property null|string                     $value_on_create
 */
#[Table('assistant_review_flags')]
class AssistantReviewFlag extends Model
{
    protected $fillable = [
        'field',
        'message',
    ];

    /**
     * @return BelongsTo<Assistant, $this>
     */
    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

    /**
     * @return BelongsTo<AssistantReview, $this>
     */
    public function createdReview(): BelongsTo
    {
        return $this->belongsTo(AssistantReview::class, 'created_review_id');
    }

    /**
     * @return BelongsTo<AssistantReview, $this>
     */
    public function resolvedReview(): BelongsTo
    {
        return $this->belongsTo(AssistantReview::class, 'resolved_review_id');
    }

    /**
     * @return HasMany<AssistantReviewFlagComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(AssistantReviewFlagComment::class, 'flag_id');
    }
}
