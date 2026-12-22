<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Policies\AssistantUserPromptPolicy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property AssistantVersion $assistantVersion
 * @property int              $assistant_version_id
 * @property int              $id
 * @property string           $text
 */
#[Table('assistant_user_prompts')]
#[UsePolicy(AssistantUserPromptPolicy::class)]
class AssistantUserPrompt extends Model
{
    protected $fillable = [
        'text',
    ];

    /**
     * @return BelongsTo<AssistantVersion, $this>
     */
    public function assistantVersion(): BelongsTo
    {
        return $this->belongsTo(AssistantVersion::class, 'assistant_version_id');
    }
}
