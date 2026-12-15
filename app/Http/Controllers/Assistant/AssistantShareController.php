<?php

declare(strict_types=1);

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\System\Database\Eloquent\ContextualScopes\Contexts\ModelScopeContext;
use LaravelJsonApi\Contracts\Routing\Route;
use LaravelJsonApi\Contracts\Store\Store as StoreContract;
use LaravelJsonApi\Laravel\Http\Controllers\Actions;

class AssistantShareController extends Controller
{
    use Actions\Destroy;
    use Actions\FetchMany;
    use Actions\Store {
        store as storeResource;
    }
    use Actions\Update;

    /**
     * Sharing must reach users the creator has no group chat with yet, so the
     * User `access` scope is lifted while JSON:API resolves the target user;
     * {@see \App\JsonApi\V1\AssistantShares\AssistantShareRequest} still limits
     * targets to shareable users.
     */
    public function store(Route $route, StoreContract $store)
    {
        return User::scopeContext()->runSandboxed(function (ModelScopeContext $context) use ($route, $store) {
            $context->disableScope('access', $context->makeDisableNotAllowedForceDisable());

            return $this->storeResource($route, $store);
        });
    }
}
