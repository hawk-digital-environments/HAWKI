<!--
  @component Capabilities block of the builder's model page: one toggle row per
  registered capability (web search, web fetch, ... — everything except the
  knowledge-base capability, which lives on the builder's Knowledge page).

  Enabling a capability stores a capability transfer string
  (`capability:<key>:<native|auto|<tool-name>>`) on the assistant draft's
  `capabilities` — unlike the concrete `aiTools` rows, these reference the
  model's native provider tools or any HAWKI tool mapped to the capability.

  Like the `aiTools`, the draft keeps every selection across model switches: a
  capability the selected model can't fulfil stays checked with a warning dot
  and is reported by `ModelToolConflictPanel`; only the selections the model
  can serve are persisted (`BuilderContext.effectiveCapabilities`).

  Capabilities that can be fulfilled more than one way get a variant picker
  (auto / native / concrete tool), using the same `RadioRowGroup` rows as the
  composer's `ToolMenuConfig` so both surfaces speak the same visual language.

  ## Usage
  ```svelte
  <CapabilitiesList
      capabilities={capabilityEntries}
      selected={selectedCapabilities}
      model={currentModel}
      onchange={onCapabilityChange}
      onModeChange={onCapabilityModeChange}
  />
  ```
-->
<script lang="ts">
    import type {AiToolOrCapability} from "$plugins/core/stores/aiToolStoreData.js";
    import type {AiModel} from "$plugins/core/schemas/resources/ai-models.schema.js";
    import {useStore} from "$lib/app/hooks/useStore.svelte.js";
    import {useTranslator} from "$lib/app/hooks/useTranslator.svelte.js";
    import RadioSwitch from "$plugins/assistants/components/radioSwitch/RadioSwitch.svelte";
    import RadioOption from "$plugins/assistants/components/radioSwitch/RadioOption.svelte";
    import RadioRowGroup from "$lib/components/ui/radio-row/RadioRowGroup.svelte";
    import RadioRow from "$lib/components/ui/radio-row/RadioRow.svelte";
    import ToolIcon from "$plugins/core/modules/chat/components/composer/utils/ToolIcon.svelte";
    import ToolStatusDot from "$plugins/assistants/modules/builder/components/aiToolComponents/ToolStatusDot.svelte";
    import InfoPopover from "$lib/components/ui/popover/InfoPopover.svelte";

    const modelStore = useStore('ai-models');
    const {__} = useTranslator();

    let {
        /** Capability wrappers to offer, in store order. */
        capabilities,
        /** Capability id → current mode ('native' | 'auto' | concrete tool name); drives toggle + variant state. */
        selected,
        /** The assistant's currently selected model; availability dots stay neutral while unset/null. */
        model = undefined,
        onchange,
        onModeChange,
    } = $props<{
        capabilities: AiToolOrCapability[];
        selected: Map<string, string>;
        model?: AiModel | null | undefined;
        onchange: (capability: AiToolOrCapability, active: boolean) => void;
        onModeChange: (capability: AiToolOrCapability, mode: string) => void;
    }>();

    const byId = $derived(new Map(capabilities.map((c: AiToolOrCapability) => [c.id, c])));
    const selectedIds = $derived([...selected.keys()]);

    // Concrete tools that can fulfill the capability on at least one model —
    // the assistant is model-agnostic, so availability is evaluated across all
    // usable models, like the composer's `ToolMenuConfig`.
    function toolOptionsFor(capability: AiToolOrCapability) {
        if (!capability.is_capability) return [];
        return capability.getTools().filter(t => modelStore.models.some(m => t.isAvailableFor(m)));
    }

    function anyModelHasNative(capability: AiToolOrCapability): boolean {
        return capability.is_capability
            && modelStore.models.some(m => capability.hasNativeCapabilityFor(m));
    }

    // Variant picker only when there is more than one way to fulfill the capability.
    function showsVariants(capability: AiToolOrCapability): boolean {
        return selected.has(capability.id)
            && (toolOptionsFor(capability).length + (anyModelHasNative(capability) ? 1 : 0)) > 1;
    }

    function modeFor(capability: AiToolOrCapability): string {
        return selected.get(capability.id) ?? 'auto';
    }

    // Availability is against the assistant's selected model; without one
    // (nothing chosen yet) the dots stay neutral/positive and every variant
    // stays enabled. Drives both each variant row's status dot and its
    // disabled state, so the two can never disagree: an unavailable variant
    // (e.g. "Native tool" on a model without the native capability) is
    // visibly disabled.
    function supportedForModel(check: (m: AiModel) => boolean): boolean {
        return !model || check(model);
    }

    function isUnsupported(capability: AiToolOrCapability): boolean {
        return !!model && !capability.isAvailableFor(model);
    }

    // A capability the selected model can't fulfil can't be switched on — the
    // parent only lists such rows once the user selected them, so the row
    // explains itself (warning dot) instead of silently vanishing. A selected
    // one stays switchable, though: dropping it is how the user resolves the
    // conflict `ModelToolConflictPanel` reports without changing the model.
    function isDisabled(capability: AiToolOrCapability): boolean {
        return !selected.has(capability.id) && isUnsupported(capability);
    }

    // A selected capability is judged by its chosen variant — the rule
    // `ModelToolConflictPanel` applies — so the row's dot never contradicts
    // the panel: "native" on a model without the native capability is a
    // conflict even when a tool could serve the capability.
    function isSupported(capability: AiToolOrCapability): boolean {
        const mode = selected.get(capability.id);

        if (!capability.is_capability || mode === undefined) {
            return !isUnsupported(capability);
        }
        if (mode === 'auto') {
            return supportedForModel(m => capability.isAvailableFor(m));
        }
        if (mode === 'native') {
            return supportedForModel(m => capability.hasNativeCapabilityFor(m));
        }
        const option = capability.getTools().find(t => t.name === mode);

        return option !== undefined && supportedForModel(m => option.isAvailableFor(m));
    }

    function handleToggle(value: string, active: boolean) {
        const capability = byId.get(value);
        if (capability) onchange(capability, active);
    }

    function handleModeChange(capability: AiToolOrCapability, mode: string) {
        onModeChange(capability, mode);
    }
</script>

<div class="capabilities-list">
    <RadioSwitch multiple value={selectedIds} onchange={handleToggle}>
        {#each capabilities as capability (capability.id)}
            <div class="capability">
                <RadioOption
                    value={capability.id}
                    label={capability.displayName}
                    description={capability.description}
                    disabled={isDisabled(capability)}
                >
                    {#snippet leading()}
                        <ToolIcon tool={capability} size={20}/>
                    {/snippet}
                    {#snippet meta()}
                        <ToolStatusDot
                            tool={capability}
                            supported={isSupported(capability)}
                            {model}
                        />
                    {/snippet}
                </RadioOption>
                {#if showsVariants(capability)}
                    <div class="capability-variants">
                        <span class="variants-label">{__('assistants.builder.tools.capabilities.variantLabel')}</span>
                        <RadioRowGroup value={modeFor(capability)} onChange={(mode) => handleModeChange(capability, mode)}>
                            <RadioRow value="auto" disabled={!supportedForModel(m => capability.isAvailableFor(m))}>
                                {__('assistants.builder.tools.capabilities.autoLabel')}
                                {#snippet trailing()}
                                    <ToolStatusDot
                                        tool={capability}
                                        supported={supportedForModel(m => capability.isAvailableFor(m))}
                                        {model}
                                        focusable={false}
                                    />
                                    <InfoPopover
                                        label={__('assistants.builder.tools.capabilities.autoLabel')}
                                        info={__('assistants.builder.tools.capabilities.autoInfo')}
                                    />
                                {/snippet}
                            </RadioRow>
                            {#if anyModelHasNative(capability)}
                                <RadioRow value="native" disabled={!supportedForModel(m => capability.hasNativeCapabilityFor(m))}>
                                    {__('assistants.builder.tools.capabilities.nativeLabel')}
                                    {#snippet trailing()}
                                        <ToolStatusDot
                                            tool={capability}
                                            supported={supportedForModel(m => capability.hasNativeCapabilityFor(m))}
                                            {model}
                                            focusable={false}
                                        />
                                        <InfoPopover
                                            label={__('assistants.builder.tools.capabilities.nativeLabel')}
                                            info={__('assistants.builder.tools.capabilities.nativeInfo')}
                                        />
                                    {/snippet}
                                </RadioRow>
                            {/if}
                            {#each toolOptionsFor(capability) as option (option.id)}
                                <RadioRow value={option.name} disabled={!supportedForModel(m => option.isAvailableFor(m))}>
                                    {option.displayName}
                                    {#snippet trailing()}
                                        <ToolStatusDot
                                            tool={option}
                                            supported={supportedForModel(m => option.isAvailableFor(m))}
                                            {model}
                                            focusable={false}
                                        />
                                        <InfoPopover label={option.displayName} info={option.description}/>
                                    {/snippet}
                                </RadioRow>
                            {/each}
                        </RadioRowGroup>
                    </div>
                {/if}
            </div>
        {/each}
    </RadioSwitch>
</div>

<style>
    .capabilities-list {
        display: flex;
        flex-direction: column;
    }

    .capability {
        display: flex;
        flex-direction: column;
    }

    .capability-variants {
        display: flex;
        flex-direction: column;
        gap: var(--space-1_5, 0.375rem);
        padding: 0 1rem 0.75rem 2.625rem;
    }

    .variants-label {
        font-size: var(--font-size-xs);
        font-weight: var(--font-weight-medium);
        color: var(--color-text-muted);
    }
</style>
