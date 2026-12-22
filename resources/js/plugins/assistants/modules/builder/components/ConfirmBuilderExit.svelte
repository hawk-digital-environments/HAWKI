<!--
  @component Exit guard for the assistant builder. Any navigation leaving the
  builder's routes is intercepted (via the router's navigation-guard API) and,
  when the session has something undecided, the user is asked what should
  happen to their work before they go.

  What is being decided depends on what the session leaves behind — see
  `BuilderContext.hasDecidableChanges`:

  - A **draft next to a live release** is always a decision, never silent:
    the user declines (the draft row is deleted; the released version stays
    exactly as it is), requests a review (the shared publish dialog opens; the
    exit completes once a stage was chosen) or keeps the draft as private (it
    is released through the private pipeline — offered only where the live
    release is not public, see `canTargetPrivate`). Not even an untouched session
    leaves quietly here — the draft row itself is the thing to decide about.
  - Any other assistant without a live version — a **create / remix** that
    minted a record, or an unreleased draft opened for edit — is kept
    (saved, under "Entwürfe") or discarded, and discarding *deletes* it. A
    record the user never touched holds nothing to decide about: it is
    deleted without asking.
  - A locked draft (under review, release in preparation) offers no decision
    at all: nothing of it can be changed, so the exit asks nothing.

  The guard never redirects: it only decides whether the navigation may
  proceed. Where "leaving the builder" goes is the sidebar's "Zurück" button to
  choose (it returns to the page the builder was opened from), which keeps a
  deliberate navigation elsewhere — the module selector, say — going where
  the user actually pointed it.

  Router guards can only cover in-app navigation. Hard document exits —
  editing the address bar, reload, tab close — are deliberately not
  confirmed: they tear this component down before any JS runs, and the
  draft autosaves server-side anyway, so they act as an implicit "keep".

  Must live inside the builder layout's subtree: it reads the BuilderContext
  owned by `pages/advanced/layout.svelte` via useBuilderContext(). The guard
  is registered for exactly as long as this component — and therefore the
  builder session — is mounted. Renders nothing except the decision dialog
  itself (which portals when open).
-->
<script lang="ts">
    import {useBuilderContext} from '$plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js';
    import {clearBuilderReturnPath} from '$plugins/assistants/modules/builder/contexts/builderReturn.js';
    import {useRouter} from '$lib/components/ui/routing/index.js';
    import {useToastContext} from '$lib/components/ui/toast/ToastContext.svelte.js';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import {ReleaseMode} from '$plugins/assistants/types/assistant/ReleaseMode';
    import {ApiError} from '$plugins/assistants/api/errors';
    import ExitDraftDialog from '$plugins/assistants/modules/builder/components/ExitDraftDialog.svelte';
    import PublishDialog from '$plugins/assistants/components/publishDialog/PublishDialog.svelte';
    import {discardOnExit, exitCaseOf, exitDialogVariant, type ExitCase, type ExitDialogVariant} from '$plugins/assistants/modules/builder/contexts/builderExit.js';

    const builder = useBuilderContext();
    const router = useRouter();
    const toast = useToastContext();
    const {__} = useTranslator();

    /** Path prefix every builder route lives under, e.g. `/new/assistants/builder/advanced`. */
    const builderBasePath = router.getPath('assistants.builder.index');

    function isBuilderPath(path: string): boolean {
        return path === builderBasePath || path.startsWith(builderBasePath + '/');
    }

    /**
     * What leaving has to settle — the state half of the exit decision
     * (`builderExit.ts`); the router guard adds the path-aware half. Read at
     * guard time, never cached: the user may have answered a dialog since.
     */
    function exitCase(): ExitCase {
        return exitCaseOf({
            isDiscarded: builder.isDiscarded,
            isCommitted: builder.isCommitted,
            loading: builder.loading,
            mode: builder.mode,
            ownsDraftRecord: builder.ownsDraftRecord,
            hasSessionChanges: builder.hasSessionChanges,
            hasDecidableChanges: builder.hasDecidableChanges,
            hasIdentity: !!builder.draft.id
        });
    }

    /** Which decision the user is being asked to make while the dialog is open. */
    let dialogVariant = $state<ExitDialogVariant>('draft');

    /** The shared publish dialog, stacked on the decision dialog by "Request review". */
    let publishOpen = $state(false);

    /** The user's answer once the dialog (and any keep/discard work behind
     *  it) has settled: leave having kept the draft, leave having discarded
     *  it, or stay in the builder. */
    type ExitDecision = 'keep' | 'discard' | 'stay';

    let exitDialogOpen = $state(false);
    let exitBusy = $state(false);
    /** The pending decision's resolver — one shared answer for every
     *  navigation that arrives while the dialog is already open. */
    let exitDecision: ((decision: ExitDecision) => void) | null = null;
    let pendingDecision: Promise<ExitDecision> | null = null;

    function askUser(variant: ExitDialogVariant): Promise<ExitDecision> {
        if (!pendingDecision) {
            dialogVariant = variant;
            exitBusy = false;
            exitDialogOpen = true;
            pendingDecision = new Promise<ExitDecision>((resolve) => {
                exitDecision = resolve;
            });
        }
        return pendingDecision;
    }

    function settleExit(decision: ExitDecision): void {
        exitDialogOpen = false;
        publishOpen = false;
        exitBusy = false;
        pendingDecision = null;
        const decide = exitDecision;
        exitDecision = null;
        decide?.(decision);
    }

    /** Keep: flush pending edits first. A failed save settles as "stay" —
     *  turning "keep" into silently lost edits is worse than staying. */
    async function keepDraft(): Promise<ExitDecision> {
        exitBusy = true;
        try {
            await builder.flushSave();
        } finally {
            exitBusy = false;
        }
        if (builder.isDirty) {
            // The autosave pipeline already reported why it couldn't save
            // (toast / inline field error).
            toast.error(__('assistants.builder.exit_dialog.keep_failed'));
            return 'stay';
        }
        return 'keep';
    }

    /**
     * Discard: decline the draft row of an assistant that has a live version
     * (the released version stays as it is), or delete an assistant without
     * one — the record this session minted, or the unreleased draft itself.
     *
     * Either failure settles as "stay" — the draft (or the record) still
     * exists, so the user must not be navigated away believing it was dealt
     * with.
     */
    async function discardSession(): Promise<ExitDecision> {
        const decidable = builder.hasDecidableChanges;
        exitBusy = true;
        try {
            await discardOnExit(builder);
        } catch (err) {
            const apiErr = ApiError.from(err);
            const message = decidable
                ? __('assistants.builder.exit_dialog.decline_failed')
                : __('assistants.builder.exit_dialog.discard_failed');
            toast.error(`${message} ${apiErr.userMessage}`);
            return 'stay';
        } finally {
            exitBusy = false;
        }
        return 'discard';
    }

    /**
     * "Request review": the exit completes once a stage was chosen — the
     * dialog's confirm lands pending edits and submits the draft; the user
     * stays if the dialog is dismissed, and also if the release itself
     * failed (the builder already reported why).
     */
    async function requestReview(stage: ReleaseMode, note: string): Promise<void> {
        exitBusy = true;
        try {
            if (await builder.requestRelease(stage, note)) {
                publishOpen = false;
                settleExit('keep');
            }
        } finally {
            exitBusy = false;
        }
    }

    /** "Keep as private": the draft goes through the private pipeline; the exit completes. */
    async function keepPrivate(): Promise<void> {
        exitBusy = true;
        try {
            if (await builder.requestRelease(ReleaseMode.PRIVATE)) {
                settleExit('keep');
            }
        } finally {
            exitBusy = false;
        }
    }

    /** Dialog wiring: a button settles the shared decision with the outcome
     *  of its work; dismissing (Escape / outside click) settles "stay". */
    async function chooseKeep(): Promise<void> {
        settleExit(await keepDraft());
    }

    async function chooseDiscard(): Promise<void> {
        settleExit(await discardSession());
    }

    // Registered for this component's lifetime: $effect's cleanup return
    // unregisters the guard when the builder layout unmounts.
    $effect(() => {
        return router.registerNavigationGuard(async ({to, from}) => {
            // Only real exits of the builder need the decision: not entering
            // it, and not navigating within it.
            if (!isBuilderPath(from) || isBuilderPath(to)) {
                return true;
            }
            const variant = exitDialogVariant(exitCase());
            if (variant !== null) {
                // A draft next to a live release is never left silently, not
                // even untouched — see the component comment.
                if (await askUser(variant) === 'stay') {
                    return false;
                }
            } else if (exitCase() === 'delete-untouched') {
                // create / remix minted a record the user never touched:
                // nothing to ask about, but leaving it behind would strand an
                // empty entry in their drafts.
                if (await discardSession() === 'stay') {
                    return false;
                }
            }
            // The session is over. Just return to the page the builder was opened from.
            clearBuilderReturnPath();
            return true;
        });
    });
</script>

<ExitDraftDialog
    bind:open={exitDialogOpen}
    busy={exitBusy}
    variant={dialogVariant}
    allowPrivate={builder.canTargetPrivate}
    onKeep={chooseKeep}
    onDiscard={chooseDiscard}
    onRequestReview={() => (publishOpen = true)}
    onKeepPrivate={keepPrivate}
    onDismiss={() => settleExit('stay')}
/>

<PublishDialog
    bind:open={publishOpen}
    busy={exitBusy}
    allowPrivate={builder.canTargetPrivate}
    onConfirm={requestReview}
/>
