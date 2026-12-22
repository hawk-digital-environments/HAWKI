<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Policies\AssistantAvatarPolicy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property AssistantVersion $assistantVersion
 * @property int              $assistant_version_id
 * @property string           $icon_css
 * @property int              $id
 * @property string           $name
 */
#[Table('assistant_avatars')]
#[UsePolicy(AssistantAvatarPolicy::class)]
class AssistantAvatar extends Model
{
    use HasFactory;
    protected $fillable = [
        'name',
        'icon_css',
    ];

    /**
     * @return BelongsTo<AssistantVersion, $this>
     */
    public function assistantVersion(): BelongsTo
    {
        return $this->belongsTo(AssistantVersion::class, 'assistant_version_id');
    }
}
