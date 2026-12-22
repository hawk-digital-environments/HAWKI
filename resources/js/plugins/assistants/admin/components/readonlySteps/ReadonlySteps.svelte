<!--
  @component The review's read-only walk along the builder's steps: a top
  bar with prev/next buttons flanking the section's name and a position
  indicator (1/4), then — laid out like the builder's own section pages —
  a page header with the section's title/description and the fields on
  paper tiles (grid-2 pairs where the builder pairs them). Step swaps use
  the sidebar's drill transition, collapsing to an instant swap under
  reduced motion.
-->
<script lang="ts">
    import ReadonlyField from './ReadonlyField.svelte';
    import Button from '$lib/components/ui/button/Button.svelte';
    import ArrowLeft01Icon from '$lib/components/ui/icons/iconset/ArrowLeft01Icon.svelte';
    import ArrowRight01Icon from '$lib/components/ui/icons/iconset/ArrowRight01Icon.svelte';
    import AssistantAvatarIcon from '$plugins/assistants/components/avatarBuilder/AssistantAvatarIcon.svelte';
    import {drillTransition} from '$lib/utils/transitions/drillTransition';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import type {ReviewTargetWire} from '$plugins/assistants/admin/api/schemas.js';
    import {BUILDER_STEPS, type BuilderStep} from '$plugins/assistants/modules/builder/contexts/builderValidationRules';

    const {__} = useTranslator();

    /** The builder's steps in its order, without the publish step: a review walks the submitted content only. */
    const STEPS: readonly BuilderStep[] = BUILDER_STEPS.filter((step) => step !== 'publish');

    interface Props {
        /** The review target whose submitted state is displayed. */
        target: ReviewTargetWire;
        step?: number;
    }

    let {target, step = $bindable(0)}: Props = $props();

    /** The drill direction of the last navigation, for the in/out transitions. */
    let direction = $state<'deeper' | 'back'>('deeper');

    function goTo(next: number): void {
        if (next < 0 || next >= STEPS.length || next === step) return;
        direction = next > step ? 'deeper' : 'back';
        step = next;
    }

    const sectionLabel = $derived(__(`assistants.builder.sidebar.${STEPS[step]}`));

    function join(texts: Array<string | null | undefined> | undefined | null, separator = ', '): string | null {
        const joined = (texts ?? []).filter((text): text is string => typeof text === 'string' && text !== '').join(separator);

        return '' === joined ? null : joined;
    }

    /** What the author's select showed for a stored setting value: the option's label, or the value itself. */
    function settingValueLabel(value: NonNullable<ReviewTargetWire['assistant_setting_values']>[number]): string {
        const option = value.setting?.ui_options?.find((candidate) => candidate.value === value.value);
        if (option?.label) return __(option.label);
        return value.value ? value.value : '—';
    }

    /** The setting values as "label: value" lines, formality/language/answer style. */
    const settingLines = $derived(
        join(target.assistant_setting_values?.map(
            value => `${__(`assistants.settings.${value.setting?.key ?? '?'}.label`)}: ${settingValueLabel(value)}`
        ), '\n')
    );

    const number = (value: number | null | undefined): string | null =>
        null !== value && undefined !== value ? String(value) : null;
</script>

<div class="readonly-steps">
    <div class="topbar">
        <Button
            class="nav"
            variant="stroke"
            iconLeft={ArrowLeft01Icon}
            aria-label={__('assistants.admin.detail.previous_step')}
            title={__('assistants.admin.detail.previous_step')}
            disabled={step === 0}
            onclick={() => goTo(step - 1)}
        />
        <div class="position">
            <span class="section">{sectionLabel}</span>
            <span class="indicator">{step + 1}/{STEPS.length}</span>
        </div>
        <Button
            class="nav"
            variant="stroke"
            iconLeft={ArrowRight01Icon}
            aria-label={__('assistants.admin.detail.next_step')}
            title={__('assistants.admin.detail.next_step')}
            disabled={step === STEPS.length - 1}
            onclick={() => goTo(step + 1)}
        />
    </div>

    <!-- The drill cell: both step levels share one grid cell during the
         swap (the nav-stack pattern from drillTransition), so the outgoing
         page's unmount never collapses the card mid-slide. -->
    <div class="stack" aria-live="polite">
        {#key step}
            <div
                class="step-page"
                in:drillTransition={{direction, distance: 120, duration: 200}}
                out:drillTransition={{direction: direction === 'deeper' ? 'back' : 'deeper', distance: 120, duration: 200}}
            >
                <header class="page-header">
                    <h3 class="page-title">{__(`assistants.builder.${STEPS[step]}.title`)}</h3>
                    <p class="page-description">{__(`assistants.builder.${STEPS[step]}.description`)}</p>
                </header>
    
                {#if step === 0}
                    <div class="fields">
                        <div class="identity">
                            {#if target.assistant_avatar?.icon_css}
                                <div class="avatar-tile">
                                    <AssistantAvatarIcon
                                        size="large"
                                        assistantAvatar={{
                                            iconCss: target.assistant_avatar.icon_css,
                                            name: target.assistant_avatar.name ?? ''
                                        }}
                                    />
                                </div>
                            {/if}
                            <div class="identity-fields">
                                <ReadonlyField
                                    label={__('assistants.builder.general.input_name')}
                                    value={target.name}
                                />
                                <ReadonlyField
                                    label={__('assistants.builder.general.input_handle')}
                                    value={target.handle}
                                />
                            </div>
                        </div>
                        <ReadonlyField
                            label={__('assistants.builder.general.input_description')}
                            value={target.description}
                        />
                        <ReadonlyField
                            label={__('assistants.builder.general.input_short_description')}
                            value={target.detail_description}
                        />
                        <div class="grid-2">
                            <ReadonlyField
                                label={__('assistants.builder.general.input_category')}
                                value={target.assistant_category ? __(target.assistant_category.text) : null}
                            />
                            <ReadonlyField
                                label={__('assistants.builder.general.input_tags')}
                                value={join(target.assistant_tags?.map(tag => tag.text))}
                            />
                        </div>
                    </div>
                {:else if step === 1}
                    <div class="fields">
                        <ReadonlyField
                            label={__('assistants.admin.detail.fields.model')}
                            value={target.model}
                        />
                        <div class="grid-2">
                            <ReadonlyField
                                label={__('assistants.builder.model.input_max_tokens')}
                                value={number(target.max_tokens)}
                            />
                            <ReadonlyField
                                label={__('assistants.builder.model.input_allow_model_select')}
                                value={null !== target.allow_model_select && undefined !== target.allow_model_select
                                    ? __(target.allow_model_select ? 'assistants.admin.detail.value_yes' : 'assistants.admin.detail.value_no')
                                    : null}
                            />
                        </div>
                        <div class="grid-2">
                            <ReadonlyField
                                label={__('assistants.builder.model.input_temperature')}
                                value={number(target.temp)}
                            />
                            <ReadonlyField
                                label={__('assistants.builder.model.input_top_p')}
                                value={number(target.top_p)}
                            />
                        </div>
                    </div>
                {:else if step === 2}
                    <div class="fields">
                        <ReadonlyField
                            label={__('assistants.builder.behaviour.input_system_prompt')}
                            value={target.system_prompt}
                            prose
                        />
                        <ReadonlyField
                            label={__('assistants.builder.behaviour.input_greeting')}
                            value={target.greeting}
                            prose
                        />
                        <ReadonlyField
                            label={__('assistants.builder.behaviour.input_starter_prompts')}
                            value={join(target.assistant_user_prompts?.map(prompt => prompt.text), '\n')}
                            prose
                        />
                        <ReadonlyField
                            label={__('assistants.admin.detail.fields.settings')}
                            value={settingLines}
                            prose
                        />
                    </div>
                {:else}
                    <div class="fields">
                        <ReadonlyField
                            label={__('assistants.admin.detail.fields.attachments')}
                            value={join(target.assistant_attachments?.map(attachment => attachment.name))}
                        />
                        <ReadonlyField
                            label={__('assistants.admin.detail.fields.tools')}
                            value={join(target.ai_tools?.map(tool => tool.name))}
                        />
                    </div>
                {/if}
            </div>
        {/key}
    </div>
</div>

<style>
    .readonly-steps {
        display: flex;
        flex-direction: column;
        gap: var(--space-4);
    }

    .topbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--space-3);
    }

    .position {
        display: flex;
        align-items: baseline;
        gap: var(--space-2);
        min-width: 0;
    }

    .section {
        font-size: var(--font-size-md);
        font-weight: var(--font-weight-medium);
        color: var(--color-text);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .indicator {
        font-size: var(--font-size-xs);
        color: var(--color-text-muted);
        font-variant-numeric: tabular-nums;
    }

    .stack {
        display: grid;
        min-width: 0;
    }

    .step-page {
        grid-area: 1 / 1;
        min-width: 0;
    }

    /* The builder section page's header metrics (see the builder layout's
       :global(.page-header) rules). */
    .page-header {
        display: flex;
        flex-direction: column;
        gap: var(--space-1);
        margin-bottom: var(--space-4);
    }

    .page-title {
        margin: 0;
        font-size: var(--font-size-lg);
        font-weight: var(--font-weight-medium);
        letter-spacing: -0.01em;
        color: var(--color-text);
    }

    .page-description {
        margin: 0;
        font-size: var(--font-size-sm);
        color: var(--color-text-muted);
    }

    .fields {
        display: flex;
        flex-direction: column;
        gap: var(--space-4);
    }

    /* The builder's two-column row for short fields. */
    .grid-2 {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: var(--space-4) var(--space-3);
    }

    @media (--bp-md-and-smaller) {
        .grid-2 {
            grid-template-columns: 1fr;
        }
    }

    /* Avatar beside the identity fields on the general step, on a tile like the fields'. */
    .identity {
        display: flex;
        align-items: center;
        gap: var(--space-4);
    }

    .avatar-tile {
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: var(--corner-md);
        border: var(--border);
        background-color: var(--color-surface-raised);
        opacity: 0.72;
        padding: var(--space-2);
    }
</style>
