import {ReviewStage, type Assistant} from '$plugins/assistants/types/assistant';
import {ReleaseMode} from '$plugins/assistants/types/assistant/ReleaseMode';

/**
 * Where an assistant's release stands, derived from its rows — the one state
 * the publish step's status tile and the dashboard surfaces read. Newest
 * outcome first: a prepared release outranks a review, a review outranks a
 * verdict, a verdict outranks what is live.
 */
export type PublishState =
    | 'draft'
    | 'under_review'
    | 'in_preparation'
    | 'released'
    | 'denied'
    | 'canceled'
    | 'blocked';

export type RowPublishState = Exclude<PublishState, 'blocked'>;

/**
 * A submission block belongs to the user, not to the assistant, so it is not
 * part of this derivation: the builder adds it on top
 * (`BuilderContext.releaseStatus`).
 */
export function publishStateOf(
    assistant: Pick<Assistant, 'draftLocked' | 'pendingRelease' | 'release' | 'review'>
): RowPublishState {
    if (assistant.pendingRelease) return 'in_preparation';
    if (assistant.draftLocked) return 'under_review';
    if (assistant.review?.status === ReviewStage.DENIED) return 'denied';
    if (assistant.review?.status === ReviewStage.CANCELED) return 'canceled';
    if (assistant.release) return 'released';
    return 'draft';
}

/**
 * Whether the author can stop the prepared release from the builder: only
 * their own **private** one. A public release is the reviewers' to control
 * (`transitions/abort`), so the page shows its state without a button.
 */
export function canAbortRelease(prepared: Pick<Assistant, 'pendingRelease'>): boolean {
    return prepared.pendingRelease?.releaseStage === ReleaseMode.PRIVATE;
}

/**
 * Whether a release may still target `private`: not while a public release
 * is live. That would take the assistant out of the store, and unpublish
 * (an org admin's tool) is the only demotion — the server refuses the target.
 */
export function canTargetPrivate(assistant: Pick<Assistant, 'release'>): boolean {
    return assistant.release === null || assistant.release.releaseStage === ReleaseMode.PRIVATE;
}

/** A submission can be withdrawn only while no reviewer has picked it up yet. */
export function canCancelSubmission(assistant: Pick<Assistant, 'draftLocked' | 'review'>): boolean {
    return assistant.draftLocked && assistant.review?.status === ReviewStage.OPEN;
}
