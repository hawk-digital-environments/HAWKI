<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Policies\AssistantCategoryPolicy;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @property int    $id
 * @property string $text
 */
#[Table('assistant_categories')]
#[UsePolicy(AssistantCategoryPolicy::class)]
class AssistantCategory extends Model
{
    use HasFactory;
    protected $fillable = [
        'text',
    ];

    /**
     * @return HasManyThrough<Assistant, AssistantVersion, $this>
     */
    public function assistants(): HasManyThrough
    {
        return $this->hasManyThrough(Assistant::class, AssistantVersion::class, 'category_id', 'id', 'id', 'assistant_id')
            ->where('assistant_versions.release_state', AssistantReleaseState::RELEASE->value);
    }
}
