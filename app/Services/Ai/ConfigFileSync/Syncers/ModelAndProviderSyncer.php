<?php
declare(strict_types=1);

namespace App\Services\Ai\ConfigFileSync\Syncers;

use App\Models\Ai\AiProvider;
use App\Services\Ai\ConfigFileSync\Contracts\ConfigSyncerInterface;
use App\Services\Ai\ModelInformation\ModelInfoFetcher;
use App\Services\Ai\Models\Capabilities\Values\NativeAiModelCapabilities;
use App\Services\Ai\Models\Identifiers\Values\AiModelIdentifier;
use App\Services\Ai\Models\Io\Values\AiModelIoMethods;
use App\Services\Ai\Models\ModelTypes\Values\WellKnownModelTypes;
use App\Services\Ai\Models\Parameters\Values\AiModelParameters;
use App\Services\Ai\Models\Repositories\AiModelDescriptionRepository;
use App\Services\Ai\Models\Repositories\AiModelRepository;
use App\Services\Ai\Models\Repositories\AiModelUsageRuleRepository;
use App\Services\Ai\Models\Settings\Values\AiModelSettings;
use App\Services\Ai\Providers\Adapters\WellKnownAdapterKeys;
use App\Services\Ai\Providers\AiProviderProxyResolver;
use App\Services\Ai\Providers\Repositories\AiProviderRepository;
use App\Services\Ai\Providers\Values\ProviderSettings;
use App\Services\Ai\Providers\Values\WellKnownProviderSettings;
use App\Services\System\UsageTypes\Contracts\WellKnownUsageTypes;
use App\Utils\JobMetrics;
use Illuminate\Container\Attributes\Config;


/**
 * Syncs AI providers and their models from the `model_providers.providers` config array into the database.
 *
 * For each provider entry the syncer:
 *  - resolves the adapter key (from the explicit `adapter_key` field or the built-in
 *    ID-to-adapter map in {@see BUILT_IN_PROVIDER_ID_TO_ADAPTER_KEY_MAP}),
 *  - creates or updates the {@see AiProvider} record via {@see AiProviderRepository::upsert()},
 *  - iterates the provider's `models` list and upserts each model, enriching it with
 *    live metadata fetched via {@see ModelInfoFetcher} (type, limits, pricing, flags, etc.),
 *  - assigns usage-type rules so models appear in the main app and/or external-app contexts,
 *  - disables all provider models that are no longer listed in the config.
 *
 * Legacy API URL suffixes (`/chat/completions`, `/completions`) are silently stripped from
 * the `api_url` to avoid breaking old configurations that hardcoded the full completion path.
 */
readonly class ModelAndProviderSyncer implements ConfigSyncerInterface
{
    private const array BUILT_IN_PROVIDER_ID_TO_ADAPTER_KEY_MAP = [
        'openAi' => WellKnownAdapterKeys::OPENAI,
        'gwdg' => WellKnownAdapterKeys::GWDG,
        'google' => WellKnownAdapterKeys::GEMINI,
        'ollama' => WellKnownAdapterKeys::OLLAMA,
        'openWebUi' => WellKnownAdapterKeys::OPEN_WEB_UI
    ];

    public function __construct(
        #[Config('model_providers.providers')]
        private array                        $providers,
        private AiModelRepository            $modelRepository,
        private AiModelDescriptionRepository $modelDescriptionRepository,
        private AiProviderRepository         $providerRepository,
        private AiProviderProxyResolver      $providerProxyResolver,
        private AiModelUsageRuleRepository   $useRuleRepository,
        private ModelInfoFetcher             $modelInfoFetcher,
    )
    {
    }

    public function getCurrentHash(): string
    {
        return md5(json_encode($this->providers));
    }

    public function sync(JobMetrics $metrics): void
    {
        foreach ($this->providers as $providerId => $rawConfig) {
            $this->syncProvider($providerId, $rawConfig, $metrics);
        }
    }

    /**
     * Creates the empty settings object each synced model starts from. Overridden by tests to
     * inject the setting registry declarations the settings object validates its keys against.
     */
    protected function makeModelSettings(): AiModelSettings
    {
        return AiModelSettings::fromArray([]);
    }

    private function syncProvider(string $providerId, array $config, JobMetrics $metrics): void
    {
        if (str_contains($providerId, AiModelIdentifier::SEPARATOR)) {
            $metrics->error(sprintf(
                'The provider ID "%s" must not contain "%s", because it is used as prefix of the model identifiers ("<provider_id>%s<model_id>").',
                $providerId,
                AiModelIdentifier::SEPARATOR,
                AiModelIdentifier::SEPARATOR
            ));
            return;
        }

        $adapterKey = $config['adapter_key'] ?? self::BUILT_IN_PROVIDER_ID_TO_ADAPTER_KEY_MAP[$providerId] ?? null;
        if (empty($adapterKey)) {
            $metrics->error(sprintf(
                'No adapter key specified for provider "%s" and no built-in adapter key found for this provider ID.',
                $providerId
            ));
            return;
        }

        $settings = ProviderSettings::fromArray([]);
        if (is_array($config['adapter'] ?? null)) {
            $settings->set(WellKnownProviderSettings::ADAPTER, $config['adapter']);
        }
        if (is_array($config['config'][WellKnownProviderSettings::MODEL_PARAMETERS] ?? null)) {
            $settings->set(
                WellKnownProviderSettings::MODEL_PARAMETERS,
                AiModelParameters::fromArray($config['config'][WellKnownProviderSettings::MODEL_PARAMETERS])
            );
        }

        $provider = $this->providerRepository->upsert(
            providerId: $providerId,
            adapterKey: $adapterKey,
            name: ucfirst($providerId),
            active: (bool)($config['active'] ?? false),
            apiUrl: !empty($config['api_url']) && is_string($config['api_url'])
                ? $this->stripWellKnownPathSuffix($config['api_url'])
                : null,
            modelStatusUrl: $config['ping_url'] ?? null,
            apiKey: $config['api_key'] ?? null,
            settings: $settings
        );

        $syncedModelIds = [];
        foreach ($config['models'] ?? [] as $modelConfig) {
            if (in_array($modelConfig['id'] ?? null, $syncedModelIds, true)) {
                $metrics->error(sprintf(
                    'The model ID "%s" is configured more than once for provider "%s", only the first entry is used.',
                    $modelConfig['id'],
                    $providerId
                ));
                continue;
            }

            $modelId = $this->syncModel($provider, $modelConfig, $metrics);
            if (!empty($modelId)) {
                $syncedModelIds[] = $modelId;
            }
        }

        $this->modelRepository->disableAllExcept($syncedModelIds, $provider);

        $metrics->increment('AI providers');
    }

    private function syncModel(AiProvider $provider, array $config, JobMetrics $metrics): string|null
    {
        $modelId = $config['id'] ?? null;
        if (empty($modelId)) {
            return null;
        }

        $settings = $this->makeModelSettings();
        $maxRounds = $this->parseMaxToolCallingRounds($config);
        if ($maxRounds !== null) {
            $settings->setMaxToolCallingRounds($maxRounds);
        }

        $parameters = AiModelParameters::fromArray([]);
        if (!empty($config['default_params'])) {
            if (!empty($config['default_params']['temp'])) {
                $parameters->setTemperature((float)$config['default_params']['temp']);
            }
            if (!empty($config['default_params']['top_p'])) {
                $parameters->setTopP((float)$config['default_params']['top_p']);
            }
        }

        $maxTokens = $this->parseMaxTokens($config);
        if ($maxTokens !== null) {
            $parameters->setMaxTokens($maxTokens);
        }

        if (!empty($config['tools']) && is_array($config['tools'])) {
            $tools = $config['tools'];

            $settings->setUseTools(($tools['tool_calling'] ?? false) === true);
            $settings->setHandleFiles(($tools['file_upload'] ?? false) === true);
            $settings->setUseNativeCapabilities(($tools['native_capabilities'] ?? false) === true);
        }

        $modelInfo = $this->modelInfoFetcher->fetchSingle($this->providerProxyResolver->resolve($provider), $modelId);

        // The config flag `tools.native_capabilities` is the authority for config-synced models: when it
        // denies native capabilities (explicitly, or implicitly via `tool_calling` being off), capabilities
        // fetched from the provider are dropped so HAWKI's own tool implementations are used instead.
        if ($modelInfo !== null && !$settings->canUseNativeCapabilities() && !empty($modelInfo->native_capabilities->toArray())) {
            $modelInfo->native_capabilities = NativeAiModelCapabilities::fromArray([]);
        }

        $model = $this->modelRepository->upsert(
            modelType: $modelInfo->model_type ?? WellKnownModelTypes::CHAT,
            provider: $provider,
            modelId: $modelId,
            active: (bool)($config['active'] ?? true),
            label: $config['label'] ?? $modelInfo->label ?? $modelId,
            input: AiModelIoMethods::fromArray($config['input'] ?? []),
            output: AiModelIoMethods::fromArray($config['output'] ?? []),
            parameters: $parameters,
            settings: $settings,
            limits: $modelInfo?->limits,
            pricing: $modelInfo?->pricing,
            flags: $modelInfo?->flags,
            nativeCapabilities: $modelInfo?->native_capabilities,
            deprecationDate: $modelInfo?->deprecation_date,
            documentationUrl: $modelInfo?->documentation_url
        );

        $this->useRuleRepository->assignTypeToModel($model, WellKnownUsageTypes::MAIN_APP);
        $this->useRuleRepository->toggleTypeOfModel(
            $model,
            WellKnownUsageTypes::EXTERNAL_APP,
            isset($config['external']) && $config['external'] === true
        );

        foreach ($modelInfo->description ?? [] as $description) {
            $this->modelDescriptionRepository->assignDescriptionToModel($model, $description);
        }

        $metrics->increment('AI models');

        return $modelId;
    }

    /**
     * Reads `max_tool_calling_rounds` from a model config entry.
     * 0 is a valid value ("no limit") and must not be skipped like with empty();
     * missing, non-numeric and negative values return null, so the registry default applies.
     */
    protected function parseMaxToolCallingRounds(array $config): int|null
    {
        $value = $config['max_tool_calling_rounds'] ?? null;
        if (!is_numeric($value) || (int)$value < 0) {
            return null;
        }

        return (int)$value;
    }

    /**
     * Reads `max_tokens` from a model config entry's `default_params`.
     * Missing, non-numeric and non-positive values return null, so the parameter
     * stays unset and the agent's built-in default applies.
     */
    protected function parseMaxTokens(array $config): int|null
    {
        $defaultParams = $config['default_params'] ?? null;
        $value = is_array($defaultParams) ? ($defaultParams['max_tokens'] ?? null) : null;
        if (!is_numeric($value) || (int)$value <= 0) {
            return null;
        }

        return (int)$value;
    }

    /**
     * This is a legacy helper to silently strip common suffixes from the API URI
     * This should avoid issues when the old api url is still hardcoded with a suffix like /v1/chat/completions.
     * Our new adapters do not like that and expect the base URI only, so we silently strip those suffixes here to avoid breaking old configurations.
     *
     * @param string $apiUri
     * @return string
     */
    protected function stripWellKnownPathSuffix(string $apiUri): string
    {
        $apiUri = strtolower($apiUri);
        $suffixes = [
            '/chat/completions',
            '/completions'
        ];
        foreach ($suffixes as $suffix) {
            if (str_ends_with($apiUri, $suffix)) {
                return substr($apiUri, 0, -strlen($suffix));
            }
        }

        return $apiUri;
    }
}
