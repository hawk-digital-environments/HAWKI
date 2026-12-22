<!--
  @component The shared publish dialog: the one place a release target is
  picked. A release always submits the assistant's **draft** — a private
  target starts the release pipeline, a public one opens a review — and this
  dialog collects the two inputs that decision takes: the stage and the
  optional version note the reviewers see. The private target is offered
  only where it is allowed (`allowPrivate`) — never above a live public
  release, which only an org admin's unpublish takes back.

  Used everywhere a release is requested: the builder's Publish step (its
  footer action), the exit dialog's "Request review", and the detail page's
  publish menu. It owns the picked stage and the note only while it is open;
  the caller performs the request in `onConfirm` and closes the dialog once
  it went through — a failed release leaves it open with its choices intact.
-->
<script lang="ts">
    import Dialog from '$lib/components/ui/dialog/Dialog.svelte';
    import Button from '$lib/components/ui/button/Button.svelte';
    import Textarea from '$lib/components/ui/textarea/Textarea.svelte';
    import RadioSwitch from '$plugins/assistants/components/radioSwitch/RadioSwitch.svelte';
    import RadioOption from '$plugins/assistants/components/radioSwitch/RadioOption.svelte';
    import SquareLock02Icon from '$lib/components/ui/icons/iconset/SquareLock02Icon.svelte';
    import CheckmarkBadge01Icon from '$lib/components/ui/icons/iconset/CheckmarkBadge01Icon.svelte';
    import GlobeIcon from '$lib/components/ui/icons/iconset/GlobeIcon.svelte';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import {ReleaseMode} from '$plugins/assistants/types/assistant/ReleaseMode';

    const {__} = useTranslator();

    /** The three release targets, in the order they are offered. */
    const STAGES = [
        {stage: ReleaseMode.PRIVATE, icon: SquareLock02Icon},
        {stage: ReleaseMode.ORGANIZATIONAL, icon: CheckmarkBadge01Icon},
        {stage: ReleaseMode.FEDERATED, icon: GlobeIcon}
    ] as const;

    interface Props {
        /** Whether the dialog is open. Owned by the caller — see the component comment. */
        open?: boolean;
        /** Disables the actions and ignores close requests while the release request is in flight. */
        busy?: boolean;
        /** Whether the private target is offered — not while a public release is live (`canTargetPrivate`). */
        allowPrivate?: boolean;
        onConfirm?: (stage: ReleaseMode, note: string) => unknown | Promise<unknown>;
        /** Dismissed via Escape or an outside click. */
        onDismiss?: () => void;
    }

    let {open = $bindable(false), busy = false, allowPrivate = true, onConfirm, onDismiss}: Props = $props();

    /** The targets on offer, in their order; without the private one where it is not allowed. */
    const stages = $derived(allowPrivate ? STAGES : STAGES.filter(({stage}) => stage !== ReleaseMode.PRIVATE));

    /** The stage picked in this dialog; it opens on the first target offered. */
    let stage = $state<ReleaseMode>(ReleaseMode.PRIVATE);
    let note = $state('');

    // Every opening starts from the same choice, without a note typed earlier.
    $effect(() => {
        if (open) {
            stage = stages[0].stage;
            note = '';
        }
    });

    function handleOpenChange(isOpen: boolean): void {
        if (!isOpen && busy) {
            return;
        }
        open = isOpen;
        if (!isOpen) {
            onDismiss?.();
        }
    }
</script>

<Dialog
    {open}
    onOpenChange={handleOpenChange}
    title={__('assistants.publish_dialog.title')}
    description={__('assistants.publish_dialog.description')}
    contentProps={{class: 'publish-dialog-content'}}
>
    <div class="picker">
        <p class="u-label">{__('assistants.publish_dialog.stage_title')}</p>
        <RadioSwitch value={stage} onchange={(value) => (stage = value as ReleaseMode)} name="publish-stage">
            {#each stages as option (option.stage)}
                <RadioOption
                    value={option.stage}
                    icon={option.icon}
                    label={__(`assistants.publish_dialog.stage.${option.stage}_label`)}
                    description={__(`assistants.publish_dialog.stage.${option.stage}_description`)}
                    disabled={busy}
                />
            {/each}
        </RadioSwitch>
    </div>

    <div class="field">
        <label class="u-label" for="publish-note">{__('assistants.publish_dialog.note_label')}</label>
        <Textarea
            id="publish-note"
            bind:value={note}
            rows={3}
            disabled={busy}
            placeholder={__('assistants.publish_dialog.note_placeholder')}
        />
        <p class="hint">{__('assistants.publish_dialog.note_hint')}</p>
    </div>

    {#snippet footer()}
        <Button variant="stroke" size="sm" disabled={busy} onclick={() => handleOpenChange(false)}>
            {__('assistants.publish_dialog.cancel')}
        </Button>
        <Button
            variant="fill"
            size="sm"
            disabled={busy}
            autofocus
            onclick={() => void onConfirm?.(stage, note.trim())}
        >
            {busy ? __('assistants.publish_dialog.busy') : __('assistants.publish_dialog.submit')}
        </Button>
    {/snippet}
</Dialog>

<style>
    :global(.publish-dialog-content.publish-dialog-content) {
        display: flex;
        flex-direction: column;
        gap: var(--space-5);
        max-width: 30rem;
    }

    .picker {
        display: flex;
        flex-direction: column;
        gap: var(--space-2);
    }

    .field {
        display: flex;
        flex-direction: column;
        gap: var(--space-2);
    }

    .hint {
        margin: 0;
        font-size: var(--font-size-xs);
        color: var(--color-text-muted);
    }

    :global(.publish-dialog-content .dialog-footer) {
        flex-wrap: wrap;
    }
</style>
