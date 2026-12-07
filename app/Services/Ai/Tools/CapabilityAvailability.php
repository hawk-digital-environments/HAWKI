<?php

declare(strict_types=1);

namespace App\Services\Ai\Tools;

use App\Models\Ai\AiModel;
use App\Models\Ai\AiTool;
use App\Services\Ai\Providers\AiProviderProxyResolver;
use App\Services\Ai\Tools\Values\ToolType;
use App\Services\Ai\Values\OnlineStatus;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;

/**
 * Whether a model can fulfil a capability: natively through its provider, or
 * through an assigned HAWKI tool. This is the server-side counterpart of the
 * assistant builder's availability rule, so a selection the builder offers is
 * never rejected on save.
 */
#[Singleton]
readonly class CapabilityAvailability
{
    public function __construct(
        private AiProviderProxyResolver $providerProxyResolver,
    ) {
    }

    /**
     * Whether the model can run the capability through its provider's native
     * tool implementation: an active model that is allowed to use native
     * capabilities, declares the capability, and belongs to an active provider
     * whose adapter implements it.
     */
    public function hasNativeSupport(AiModel $model, string $capabilityKey): bool
    {
        if (!$model->active
            || !$model->settings->canUseNativeCapabilities()
            || !$model->native_capabilities->has($capabilityKey)) {
            return false;
        }

        $model->loadMissing('provider');

        $provider = $this->providerProxyResolver->resolveForModel($model);

        return $provider->active
            && $provider->adapter->getNativeToolFactoryForCapability($capabilityKey) !== null;
    }

    /**
     * The active, non-offline tools assigned to the model that serve the
     * capability by their effective capability key.
     *
     * @return Collection<int, AiTool>
     */
    public function fulfillingTools(AiModel $model, string $capabilityKey): Collection
    {
        $model->loadMissing('tools.server');

        return $model->tools
            ->filter(static fn (AiTool $tool): bool => $tool->active
                && $tool->getEffectiveCapability() === $capabilityKey
                && !self::isOffline($tool))
            ->values();
    }

    /**
     * Mode-aware availability of a capability transfer string's inner tool:
     * `native` needs native support, `auto` accepts native or an assigned tool,
     * anything else is a concrete tool name that must be assigned to the model.
     */
    public function isFulfillable(AiModel $model, string $capabilityKey, string $innerTool): bool
    {
        return match ($innerTool) {
            'native' => $this->hasNativeSupport($model, $capabilityKey),
            'auto' => $this->hasNativeSupport($model, $capabilityKey)
                || $this->fulfillingTools($model, $capabilityKey)->isNotEmpty(),
            default => $this->fulfillingTools($model, $capabilityKey)->contains('name', $innerTool),
        };
    }

    /**
     * Same status rule as the `status` attribute of the ai-tools resource:
     * function tools are always online, MCP tools follow their server.
     */
    private static function isOffline(AiTool $tool): bool
    {
        if ($tool->type === ToolType::FUNCTION) {
            return false;
        }

        return $tool->server?->status === OnlineStatus::OFFLINE;
    }
}
