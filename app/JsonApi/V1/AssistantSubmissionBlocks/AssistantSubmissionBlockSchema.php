<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantSubmissionBlocks;

use App\Models\Assistants\AssistantSubmissionBlock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use LaravelJsonApi\Eloquent\Fields\DateTime;
use LaravelJsonApi\Eloquent\Fields\ID;
use LaravelJsonApi\Eloquent\Fields\Relations\BelongsTo;
use LaravelJsonApi\Eloquent\Fields\Str;
use LaravelJsonApi\Eloquent\Pagination\PagePagination;
use LaravelJsonApi\Eloquent\Schema;

/**
 * One org-admin submission block per user. The index is policy-scoped:
 * org admins see the blocks of their organizations' users, everyone else
 * exactly their own row.
 */
class AssistantSubmissionBlockSchema extends Schema
{
    public static string $model = AssistantSubmissionBlock::class;
    protected bool $selfLink = false;

    public static function type(): string
    {
        return 'assistant-submission-blocks';
    }

    public function fields(): array
    {
        return [
            ID::make(),
            Str::make('reason')->readOnly(),
            DateTime::make('lifted_at')->readOnly(),
            DateTime::make('created_at')->readOnly()->sortable(),
            DateTime::make('updated_at')->readOnly()->sortable(),
            BelongsTo::make('user', 'user')->type('users')->readOnly(),
            BelongsTo::make('blocked_by_user', 'blockedBy')->type('users')->readOnly(),
        ];
    }

    public function filters(): array
    {
        return [];
    }

    public function pagination(): ?PagePagination
    {
        return PagePagination::make();
    }

    public function indexQuery(?Request $request, Builder $query): Builder
    {
        $user = $request?->user();

        if (null === $user) {
            return $query->whereRaw('1 = 0');
        }

        // Each user lives in exactly one organization: an org admin's scope is
        // the set of users of every organization they administer. The blocked
        // users are resolved without the User `access` scope, which would hide
        // colleagues outside one's own group chats.
        $administered = $user->organizations()
            ->wherePivot('role', 'admin')
            ->pluck('organizations.id')
            ->all();

        return $query->where(static function (Builder $scoped) use ($user, $administered): void {
            $scoped->whereHas('user', static function (Builder $userQuery) use ($administered): void {
                $userQuery->withoutGlobalScopes()
                    ->whereHas('organizations', static fn (Builder $organizationQuery): Builder => $organizationQuery->whereIn('organizations.id', $administered));
            })->orWhere('assistant_submission_blocks.user_id', $user->id);
        });
    }
}
