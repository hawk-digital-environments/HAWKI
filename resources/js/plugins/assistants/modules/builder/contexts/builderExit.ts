import type {BuilderContext} from './BuilderContext.svelte.js';

/**
 * What leaving the builder has to settle, read from the session's state —
 * the decision half of the exit guard (`ConfirmBuilderExit.svelte` adds the
 * path-aware half). One of:
 *
 * - `none` — nothing is open: the record is gone (deleted, or its draft row
 *   declined), the outcome was committed, or the session is not up yet. A
 *   locked draft lands here too: nothing of it can be changed, so there is
 *   nothing to decide.
 * - `delete-untouched` — a record this session minted that nobody edited:
 *   deleted without asking, since leaving it would strand an empty entry.
 * - `keep-or-discard` — an assistant without a live version: keep the draft
 *   (saved, under "Entwürfe") or discard it, which deletes the assistant.
 * - `decide` — a draft next to a live release: never left silently, not even
 *   untouched. Decline (the draft row is deleted), request review, or keep
 *   as private.
 */
export type ExitCase = 'none' | 'delete-untouched' | 'keep-or-discard' | 'decide';

/** The session state the exit decision reads — a subset of {@link BuilderContext}. */
export type ExitSession = Pick<
    BuilderContext,
    'isDiscarded' | 'isCommitted' | 'loading' | 'mode' | 'ownsDraftRecord' | 'hasSessionChanges' | 'hasDecidableChanges'
> & {
    /** Whether the server has minted the identity (there is a record to decide about). */
    hasIdentity: boolean;
};

export function exitCaseOf(session: ExitSession): ExitCase {
    if (session.isDiscarded || session.isCommitted) {
        return 'none';
    }
    if (session.loading || session.mode === 'init' || !session.hasIdentity) {
        return 'none';
    }
    if (session.hasDecidableChanges) {
        return 'decide';
    }
    if (session.hasSessionChanges) {
        return 'keep-or-discard';
    }
    return session.ownsDraftRecord ? 'delete-untouched' : 'none';
}

/** The two decisions the exit dialog can present (see `ExitDraftDialog.svelte`). */
export type ExitDialogVariant = 'draft' | 'decide';

/** Which decision the dialog presents; `null` when it does not open. */
export function exitDialogVariant(exitCase: ExitCase): ExitDialogVariant | null {
    if (exitCase === 'decide') return 'decide';
    return exitCase === 'keep-or-discard' ? 'draft' : null;
}

/**
 * What "discard" deletes: the **draft row** of an assistant that has a live
 * version (the released version stays exactly as it is), or an assistant
 * without one — the record this session minted, or the unreleased draft
 * itself. The target is read once, before anything async runs, so a state
 * change during the request cannot swap what is being deleted.
 */
export async function discardOnExit(session: Pick<BuilderContext, 'hasDecidableChanges' | 'discardChanges' | 'discardDraft'>): Promise<void> {
    return session.hasDecidableChanges ? session.discardChanges() : session.discardDraft();
}
