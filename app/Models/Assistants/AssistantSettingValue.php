<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Policies\AssistantSettingValuePolicy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property AssistantVersion      $assistantVersion
 * @property int                   $assistant_version_id
 * @property int                   $id
 * @property null|AssistantSetting $setting
 * @property int                   $setting_id
 * @property null|mixed            $value
 */
#[Table('assistant_setting_values')]
#[UsePolicy(AssistantSettingValuePolicy::class)]
class AssistantSettingValue extends Model
{
    use HasFactory;
    protected $fillable = [
        'setting_id',
        'value',
    ];

    /**
     * @return BelongsTo<AssistantVersion, $this>
     */
    public function assistantVersion(): BelongsTo
    {
        return $this->belongsTo(AssistantVersion::class, 'assistant_version_id');
    }

    /**
     * @return BelongsTo<AssistantSetting, $this>
     */
    public function setting(): BelongsTo
    {
        return $this->belongsTo(AssistantSetting::class, 'setting_id');
    }

    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }
}
