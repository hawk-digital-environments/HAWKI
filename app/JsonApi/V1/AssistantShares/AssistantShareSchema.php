<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantShares;

use App\Models\Assistants\AssistantSharedUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use LaravelJsonApi\Eloquent\Fields\DateTime;
use LaravelJsonApi\Eloquent\Fields\ID;
use LaravelJsonApi\Eloquent\Fields\Relations\BelongsTo;
use LaravelJsonApi\Eloquent\Fields\Str;
use LaravelJsonApi\Eloquent\Filters\Where;
use LaravelJsonApi\Eloquent\Schema;

/**
 * One person on an assistant's viewer or co-creator list. Creator-only:
 * the index lists the shares of the caller's own assistants.
 */
class AssistantShareSchema extends Schema
{
    public static string $model = AssistantSharedUser::class;
    protected bool $selfLink = false;
    protected $defaultSort = '-created_at';

    public static function type(): string
    {
        return 'assistant-shares';
    }

    public function fields(): array
    {
        return [
            ID::make(),
            Str::make('role'),
            DateTime::make('created_at')->sortable()->readOnly(),
            DateTime::make('updated_at')->readOnly(),
            BelongsTo::make('assistant')->type('assistants'),
            BelongsTo::make('user')->type('users'),
        ];
    }

    public function filters(): array
    {
        return [
            Where::make('assistant', 'assistant_id'),
            AssistantShareRoleFilter::make(),
        ];
    }

    public function indexQuery(?Request $request, Builder $query): Builder
    {
        $user = $request?->user();

        if (null === $user) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('assistant', static fn (Builder $assistantQuery) => $assistantQuery->where('creator_id', $user->id));
    }
}
