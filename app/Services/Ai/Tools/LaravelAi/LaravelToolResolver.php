<?php
declare(strict_types=1);


namespace App\Services\Ai\Tools\LaravelAi;


use App\Models\Ai\AiTool;
use App\Services\Ai\Agents\Values\AgentRequestContext;
use App\Services\Ai\Tools\Exceptions\ToolNotFoundException;
use App\Services\Ai\Tools\LaravelAi\Events\NativeToolResolvedFilterEvent;
use App\Services\Ai\Tools\LaravelAi\Events\ToolByNameResolvedFilterEvent;
use App\Services\Ai\Tools\LaravelAi\Events\ToolForCapabilityResolvedFilterEvent;
use App\Services\Ai\Values\OnlineStatus;
use Illuminate\Container\Attributes\Singleton;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Providers\Tools\ProviderTool;

/**
 * Resolves the correct {@see Tool} instance for a given capability or name within an agent request.
 *
 * Three resolution strategies are provided:
 *
 * 1. **Native provider tool** (`resolveNativeToolForCapability`) — asks the AI provider adapter
 *    for a built-in implementation of the capability (e.g. a provider-side web-search tool).
 *    Throws {@see ToolNotFoundException} when the active provider does not support the capability.
 *
 * 2. **HAWKI tool by capability** (`resolveToolForCapability`) — finds the first active
 *    {@see AiTool} on the current model whose effective capability matches the key and whose
 *    MCP server is not offline, then converts it via {@see LaravelToolConverter}. Throws when
 *    no matching tool is found.
 *
 * 3. **HAWKI tool by name** (`resolveToolByName`) — finds a tool by its exact `name` field
 *    on the current model and converts it. Throws when the name is not present.
 *
 * Each strategy fires a filter event after resolution, giving listeners the opportunity to
 * swap or decorate the resolved tool before it is handed to the agent.
 */
#[Singleton]
class LaravelToolResolver
{
    public function __construct(
        private readonly LaravelToolConverter $toolConverter
    )
    {
    }

    /**
     * Resolves a native provider-side tool for the given capability key.
     *
     * Delegates to the provider adapter's `getNativeToolFactoryForCapability()` method.
     * Use this when you want the provider's own implementation (e.g. OpenAI's built-in
     * web search) rather than an MCP- or PHP-backed HAWKI tool.
     *
     * @throws ToolNotFoundException when the active provider has no native tool for the capability.
     */
    public function resolveNativeToolForCapability(
        string              $capabilityKey,
        AgentRequestContext $context,
        array               $toolSettings = []
    ): ProviderTool
    {
        $providerToolFactory = $context->provider->adapter->getNativeToolFactoryForCapability($capabilityKey);
        if (!$providerToolFactory) {
            throw ToolNotFoundException::forProviderNotSupportingCapability($capabilityKey);
        }

        $tool = $providerToolFactory($context, $toolSettings);

        return NativeToolResolvedFilterEvent::dispatch($tool, $capabilityKey, $context, $toolSettings)->getTool();
    }

    /**
     * Resolves the first active HAWKI tool on the current model that matches the capability key.
     *
     * Only tools whose `active` flag is set and whose MCP server is not offline
     * ({@see hasOfflineServer()}) are considered, preventing the agent from calling a tool
     * whose server is known to be down.
     *
     * @throws ToolNotFoundException when no eligible tool is found for the capability.
     */
    public function resolveToolForCapability(
        string              $capabilityKey,
        AgentRequestContext $context,
        array               $toolSettings = []
    ): Tool
    {
        $hawkiTool = $context->model->tools->firstWhere(function (AiTool $tool) use ($capabilityKey) {
            return $tool->getEffectiveCapability() === $capabilityKey
                && !$this->hasOfflineServer($tool)
                && $tool->active;
        });

        if (!$hawkiTool) {
            throw ToolNotFoundException::forCapability($capabilityKey);
        }

        $tool = $this->toolConverter->convert(
            $hawkiTool,
            $toolSettings,
            $this->modelRunCeiling($context)
        );

        return ToolForCapabilityResolvedFilterEvent::dispatch($tool, $capabilityKey, $context, $hawkiTool, $toolSettings)->getTool();
    }

    /**
     * Resolves a HAWKI tool by its exact `name` field on the current model.
     *
     * The tool must be attached to the current model, and — when it lives on
     * an MCP server — that server must not be offline ({@see hasOfflineServer()}),
     * mirroring the guard of {@see resolveToolForCapability()}. No `active` check
     * is applied: the by-name form is an explicit pick, not a discovery.
     *
     * @throws ToolNotFoundException when no tool with the given name exists on the model,
     *         or its MCP server is offline.
     */
    public function resolveToolByName(
        string              $toolName,
        AgentRequestContext $context,
        array               $toolSettings = []
    ): Tool
    {
        $hawkiTool = $context->model->tools->firstWhere(function (AiTool $tool) use ($toolName) {
            return $tool->name === $toolName;
        });

        if (!$hawkiTool) {
            throw ToolNotFoundException::forName($toolName);
        }

        if ($this->hasOfflineServer($hawkiTool)) {
            throw ToolNotFoundException::forOfflineServer($toolName);
        }

        $tool = $this->toolConverter->convert(
            $hawkiTool,
            $toolSettings,
            $this->modelRunCeiling($context)
        );

        return ToolByNameResolvedFilterEvent::dispatch($tool, $toolName, $context, $toolSettings)->getTool();
    }

    /**
     * Returns the model's tool-calling round limit to enforce as the default per-tool
     * call ceiling on resolved tools (used only by tools that declare no ceiling of
     * their own — see {@see AbstractTool::applyDefaultMaxRuns()}).
     */
    private function modelRunCeiling(AgentRequestContext $context): int
    {
        return $context->model->settings->getMaxToolCallingRounds();
    }

    /**
     * Whether the tool sits on an MCP server that is known to be down.
     *
     * {@see OnlineStatus::OFFLINE} is the only server status that blocks resolution, for
     * capability and by-name resolution alike: a server that was not checked yet
     * ({@see OnlineStatus::UNKNOWN}) and a tool without a server (function tools) are
     * resolved. A server that does not answer then fails at call time
     * (`LaravelMcpTool::__invoke`), degrading the run instead of aborting it. This mirrors
     * the frontend, which treats only `offline` as unavailable.
     */
    private function hasOfflineServer(AiTool $tool): bool
    {
        return $tool->server?->status === OnlineStatus::OFFLINE;
    }
}
