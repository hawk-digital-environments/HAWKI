<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Models\User;
use App\Policies\AssistantSubmissionBlockPolicy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property null|User                       $blockedBy
 * @property null|int                        $blocked_by_user_id
 * @property null|\Illuminate\Support\Carbon $created_at
 * @property int                             $id
 * @property null|\Illuminate\Support\Carbon $lifted_at
 * @property string                          $reason
 * @property null|\Illuminate\Support\Carbon $updated_at
 * @property User                            $user
 * @property int                             $user_id
 */
#[Table('assistant_submission_blocks')]
#[UsePolicy(AssistantSubmissionBlockPolicy::class)]
class AssistantSubmissionBlock extends Model
{
    protected $fillable = [
        'reason',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        // Unscoped: whoever may see the block may see who is blocked, whether or not the "known users" scope would show them that user.
        return $this->belongsTo(User::class, 'user_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by_user_id')->withoutGlobalScopes();
    }

    protected function casts(): array
    {
        return [
            'lifted_at' => 'datetime',
        ];
    }
}
