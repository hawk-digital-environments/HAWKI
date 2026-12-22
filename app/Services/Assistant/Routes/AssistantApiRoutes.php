<?php

declare(strict_types=1);

namespace App\Services\Assistant\Routes;

use App\Http\Controllers\Assistant\AssistantAvatarController;
use App\Http\Controllers\Assistant\AssistantCategoryController;
use App\Http\Controllers\Assistant\AssistantController;
use App\Http\Controllers\Assistant\AssistantFeedbackController;
use App\Http\Controllers\Assistant\AssistantGuideTurnController;
use App\Http\Controllers\Assistant\AssistantReviewController;
use App\Http\Controllers\Assistant\AssistantSettingController;
use App\Http\Controllers\Assistant\AssistantSettingValueController;
use App\Http\Controllers\Assistant\AssistantSubmissionBlockController;
use App\Http\Controllers\Assistant\AssistantTagController;
use App\Http\Controllers\Assistant\AssistantUserPromptController;
use App\Http\Controllers\Assistant\AssistantVersionsController;
use App\Http\Controllers\ClientSchemaController;
use App\Services\Assistant\Values\AssistantReviewTransition;
use Illuminate\Support\Facades\Route;
use LaravelJsonApi\Laravel\Routing\ActionRegistrar;
use LaravelJsonApi\Laravel\Routing\Relationships;
use LaravelJsonApi\Laravel\Routing\ResourceRegistrar;

/**
 * Registers the Assistant slice's API surface: the JSON:API resources and
 * their relationship/action routes, plus the client-schema route the
 * assistants frontend plugin bootstraps from.
 *
 * Routes live with their slice so the future plugin package ships them via
 * its own route file (plugin system §1.5) — that file calls this registrar
 * unchanged.
 */
final class AssistantApiRoutes
{
    /**
     * The slice's plain routes. Called from the authenticated API-prefix
     * group in `routes/api.php`.
     */
    public static function plainRoutes(): void
    {
        Route::get('/assistants/schema', ClientSchemaController::class);

        // The builder guide's turns: a create-operation on the guide
        // conversation of one assistant, authorized by the update gate in
        // the request (see AssistantBuilderGuideRequest).
        Route::post('/assistants/{assistant}/guide-turns', AssistantGuideTurnController::class)
            ->name('api.assistants.guide-turns.store');
    }

    /**
     * The slice's JSON:API resources. Called from inside the server's
     * authenticated resources closure in `routes/api.php`.
     */
    public static function jsonApiResources(ResourceRegistrar $server): void
    {
        $server->resource('assistants', AssistantController::class)
            ->relationships(static function (Relationships $relationships): void {
                $relationships->hasOne('assistant_category')->readOnly();
                $relationships->hasOne('draft')->readOnly();
                $relationships->hasOne('release')->readOnly();
                $relationships->hasOne('pending_release')->readOnly();
                $relationships->hasMany('reviews')->readOnly();
                $relationships->hasOne('creator')->readOnly();
                $relationships->hasOne('remix_creator')->readOnly();
                $relationships->hasOne('remixed_assistant')->readOnly();
                $relationships->hasOne('organization')->readOnly();
                $relationships->hasMany('assistant_feedback')->readOnly();
                $relationships->hasMany('shared_users')->readOnly();
            })
            ->actions(static function (ActionRegistrar $actions): void {
                // Collection-level read: which of the comma-separated
                // `handles` query values exist (handle-namespace probe, no
                // {id} — see AssistantHandlesRequest).
                $actions->get('actions/handles', 'handles');
                $actions->withId()->post('actions/remix', 'remix');
                $actions->withId()->post('actions/release', 'release');
                $actions->withId()->post('actions/unpublish', 'unpublish');
                $actions->withId()->post('actions/abort-release', 'abortRelease');
                $actions->withId()->post('actions/favorite', 'addFavorite');
                $actions->withId()->delete('actions/favorite', 'removeFavorite');
                $actions->withId()->get('actions/share', 'listShares');
                $actions->withId()->post('actions/share', 'syncShares');
                $actions->withId()->post('actions/share-link', 'createShareLink');
                $actions->withId()->delete('actions/share-link', 'invalidateShareLink');
                // Collection-level: the token names the assistant, and the
                // redeemer cannot see it before redeeming.
                $actions->post('actions/redeem-share-link', 'redeemShareLink')
                    ->middleware('throttle:20,1');
                $actions->withId()->post('actions/attachment', 'uploadAttachment');
                $actions->withId()->delete('actions/attachment', 'deleteAttachment');
            });

        // The content rows: draft editing lives here, so only the draft
        // write surface is registered (no index).
        $server->resource('assistant-versions', AssistantVersionsController::class)
            ->only('show', 'store', 'update', 'destroy')
            ->relationships(static function (Relationships $relationships): void {
                $relationships->hasMany('assistant_attachments')->readOnly();
                $relationships->hasMany('ai_tools');
                $relationships->hasMany('assistant_tags');
                $relationships->hasMany('assistant_setting_values')->readOnly();
                $relationships->hasOne('assistant_avatar')->readOnly();
                $relationships->hasMany('assistant_user_prompts')->readOnly();
                $relationships->hasOne('assistant_category')->readOnly();
                $relationships->hasMany('reviews')->readOnly();
                $relationships->hasOne('assistant')->readOnly();
            });

        $server->resource('assistant-avatars', AssistantAvatarController::class)
            ->only('index', 'show', 'store', 'update', 'destroy')
            ->relationships(static function (Relationships $relationships): void {
                $relationships->hasOne('assistant_version')->readOnly();
            });

        $server->resource('assistant-categories', AssistantCategoryController::class)
            ->only('index', 'show')
            ->relationships(static function (Relationships $relationships): void {
                $relationships->hasMany('assistants')->readOnly();
            });

        $server->resource('assistant-tags', AssistantTagController::class)
            ->only('index', 'show', 'store');

        $server->resource('assistant-reviews', AssistantReviewController::class)
            ->only('index', 'show', 'update')
            ->relationships(static function (Relationships $relationships): void {
                $relationships->hasOne('assistant')->readOnly();
                $relationships->hasOne('assistant_version')->readOnly();
                $relationships->hasOne('reviewer')->readOnly();
            })
            ->actions(static function (ActionRegistrar $actions): void {
                // Collection-level probe: may the signed-in user decide
                // reviews at all (class-level verdict, no {id}).
                $actions->get('actions/permissions', 'permissions');
                // Data-less decisions: the route constraint closes the name
                // space, unknown names answer 404 before any controller runs.
                $actions->withId()->post('transitions/{transition}', 'transition')
                    ->where('transition', implode('|', AssistantReviewTransition::values()));
            });

        $server->resource('assistant-settings', AssistantSettingController::class)
            ->only('index', 'show')
            ->relationships(static function (Relationships $relationships): void {
                $relationships->hasMany('values')->readOnly();
            });

        $server->resource('assistant-setting-values', AssistantSettingValueController::class)
            ->only('index', 'show', 'store', 'update', 'destroy')
            ->relationships(static function (Relationships $relationships): void {
                $relationships->hasOne('assistant_version')->readOnly();
                $relationships->hasOne('setting')->readOnly();
            });

        // assistant-user-prompts and assistant-feedback are write-only resources: the
        // `assistant` relationship is set on create, but neither exposes relationship
        // read endpoints, so no ->relationships() block is registered.
        $server->resource('assistant-user-prompts', AssistantUserPromptController::class)
            ->only('store', 'destroy');

        $server->resource('assistant-feedback', AssistantFeedbackController::class)
            ->only('store');

        // Org-admin submission blocks: a policy-scoped index plus the
        // collection-level set/lift pair.
        $server->resource('assistant-submission-blocks', AssistantSubmissionBlockController::class)
            ->only('index')
            ->actions(static function (ActionRegistrar $actions): void {
                $actions->post('actions/block', 'block');
                $actions->post('actions/unblock', 'unblock');
            });
    }
}
