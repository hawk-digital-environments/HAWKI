<!--
  @component Decision shown when the user leaves the builder with something
  undecided. Which decision depends on `variant`:

  - `'draft'` — the assistant has no live version (a create / remix session,
    or an unreleased draft opened for edit): keep it (saved, visible under
    "Entwürfe") or discard it (the assistant is permanently deleted).
  - `'decide'` — the session edited a draft that sits next to a live release.
    That draft is never left silently; the released version is not on the
    table, the draft is. Three decisions: decline (the draft row is deleted,
    the released version stays as it is), request review (the shared publish
    dialog opens; the exit completes once a stage was chosen) or keep as
    private (the draft is released privately through the pipeline) — the
    last only while `allowPrivate` holds: above a live public release it
    would take the assistant out of the store, which only unpublish may.

  Escape and outside clicks dismiss the dialog, meaning "neither — continue
  editing" (stay in the builder); both are reported through onDismiss.

  The owner controls `open` entirely: this component never closes itself
  (on keep/discard the owner settles the decision once its work is done —
  the guard's verdict then has the router navigate away; on dismiss the
  owner settles it as "stay"), so the only prop mutation is none at all.
  Close requests arriving while `busy` are ignored — the pending
  keep/discard is about to settle the dialog one way or the other.
-->
<script lang="ts">
    import Dialog from '$lib/components/ui/dialog/Dialog.svelte';
    import Button from '$lib/components/ui/button/Button.svelte';
    import type {ExitDialogVariant} from '$plugins/assistants/modules/builder/contexts/builderExit';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';

    const {__} = useTranslator();

    interface Props {
        /** Whether the dialog is open. Owned by the caller — see the component comment. */
        open?: boolean;
        /** Disables the actions and close requests while a keep/discard request is in flight. */
        busy?: boolean;
        /** Which decision to present — see the component comment. */
        variant?: ExitDialogVariant;
        /** `'decide'` only: whether "keep as private" is offered — not above a live public release. */
        allowPrivate?: boolean;
        /** `'draft'`: keep — save pending edits, then leave the builder. */
        onKeep?: () => unknown | Promise<unknown>;
        /** `'draft'`: discard — delete the assistant, then leave. `'decide'`: decline — delete the draft row, then leave. */
        onDiscard?: () => unknown | Promise<unknown>;
        /** `'decide'` only: request review — the owner opens the shared publish dialog. */
        onRequestReview?: () => void;
        /** `'decide'` only: keep as private — release the draft through the private pipeline, then leave. */
        onKeepPrivate?: () => unknown | Promise<unknown>;
        /** Dismissed via Escape or an outside click: continue editing in the builder. */
        onDismiss?: () => void;
    }

    let {
        open = $bindable(false),
        busy = false,
        variant = 'draft',
        allowPrivate = true,
        onKeep,
        onDiscard,
        onRequestReview,
        onKeepPrivate,
        onDismiss
    }: Props = $props();

    /** Each variant's copy, resolved together so the markup below stays one
     *  set of slots rather than branching per string. */
    const t = $derived(
        variant === 'decide'
            ? {
                title: __('assistants.builder.exit_dialog.decide_title'),
                description: __(
                    allowPrivate
                        ? 'assistants.builder.exit_dialog.decide_description'
                        : 'assistants.builder.exit_dialog.decide_description_public_release'
                ),
                decline: __('assistants.builder.exit_dialog.decide_decline'),
                keepPrivate: __('assistants.builder.exit_dialog.decide_keep_private'),
                requestReview: __('assistants.builder.exit_dialog.decide_request_review')
            }
            : {
                title: __('assistants.builder.exit_dialog.title'),
                description: __('assistants.builder.exit_dialog.description'),
                keep: __('assistants.builder.exit_dialog.keep'),
                discard: __('assistants.builder.exit_dialog.discard')
            }
    );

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
    title={t.title}
    description={t.description}
    closable={false}
    contentProps={{class: 'exit-draft-dialog-content'}}
>
    {#snippet footer()}
        {#if variant === 'decide'}
            <Button variant="delete" size="sm" disabled={busy} onclick={onDiscard}>
                {t.decline}
            </Button>
            {#if allowPrivate}
                <Button variant="stroke" size="sm" disabled={busy} onclick={onKeepPrivate}>
                    {t.keepPrivate}
                </Button>
            {/if}
            <Button variant="fill" size="sm" disabled={busy} autofocus onclick={onRequestReview}>
                {t.requestReview}
            </Button>
        {:else}
            <Button variant="delete" size="sm" disabled={busy} onclick={onDiscard}>
                {t.discard}
            </Button>
            <Button variant="fill" size="sm" disabled={busy} autofocus onclick={onKeep}>
                {t.keep}
            </Button>
        {/if}
    {/snippet}
</Dialog>

<style>
    /* Wider than ConfirmDialog's 22rem: the action buttons with their German
       labels need one row. */
    :global(.exit-draft-dialog-content.exit-draft-dialog-content) {
        max-width: 32rem;
    }

    /* Safety net for narrow viewports, where the two buttons exceed the
       available width: stack instead of overflowing. */
    :global(.exit-draft-dialog-content .dialog-footer) {
        flex-wrap: wrap;
    }
</style>
