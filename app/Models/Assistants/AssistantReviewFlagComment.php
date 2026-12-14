<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property null|\Illuminate\Support\Carbon $created_at
 * @property AssistantReviewFlag             $flag
 * @property int                             $flag_id
 * @property int                             $id
 * @property string                          $message
 * @property null|\Illuminate\Support\Carbon $updated_at
 * @property User                            $user
 * @property int                             $user_id
 */
#[Table('assistant_review_flag_comments')]
class AssistantReviewFlagComment extends Model
{
    protected $fillable = [
        'message',
    ];

    /**
     * @return BelongsTo<AssistantReviewFlag, $this>
     */
    public function flag(): BelongsTo
    {
        return $this->belongsTo(AssistantReviewFlag::class, 'flag_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
