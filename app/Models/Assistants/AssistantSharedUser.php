<?php

declare(strict_types=1);

namespace App\Models\Assistants;

use App\Models\User;
use App\Policies\AssistantSharedUserPolicy;
use App\Services\Assistant\Values\AssistantShareRole;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the assistant_shared_users pivot: a viewer
 * (`can_edit` false) or a co-creator (`can_edit` true). Served as the
 * `assistant-shares` resource, and eager-loaded directly by share checks
 * (see AssistantSchema::with()).
 *
 * @property Assistant          $assistant
 * @property int                $assistant_id
 * @property bool               $can_edit
 * @property int                $id
 * @property AssistantShareRole $role
 * @property User               $user
 * @property int                $user_id
 */
#[UsePolicy(AssistantSharedUserPolicy::class)]
class AssistantSharedUser extends Model
{
    protected $table = 'assistant_shared_users';

    protected $fillable = [
        'assistant_id',
        'user_id',
        'can_edit',
        'role',
    ];

    /**
     * @return BelongsTo<Assistant, $this>
     */
    public function assistant(): BelongsTo
    {
        return $this->belongsTo(Assistant::class);
    }

    /**
     * Without the User model's scopes: the `access` scope would hide freshly
     * shared strangers from the very list that shared them.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScopes();
    }

    /**
     * The role as the API names it; stored as the `can_edit` flag.
     *
     * @return Attribute<AssistantShareRole, AssistantShareRole|string>
     */
    protected function role(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value, array $attributes): AssistantShareRole => ($attributes['can_edit'] ?? false)
                ? AssistantShareRole::CO_CREATOR
                : AssistantShareRole::VIEWER,
            set: static fn (AssistantShareRole|string $role): array => [
                'can_edit' => AssistantShareRole::from($role instanceof AssistantShareRole ? $role->value : $role)->canEdit(),
            ],
        );
    }

    protected function casts(): array
    {
        return [
            'can_edit' => 'boolean',
        ];
    }
}
