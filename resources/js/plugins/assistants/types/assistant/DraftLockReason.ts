import z from 'zod';

/**
 * Why an assistant's draft is read-only right now — the server-derived lock
 * reason of the identity (`AssistantLockReason` on the backend).
 *
 * Kept as a TypeScript enum so the members can be used as values in the UI;
 * {@link DraftLockReasonSchema} is the matching Zod validator.
 */
export enum DraftLockReason {
    /** An open or in-progress review sits on the assistant. */
    REVIEW_PENDING = 'review_pending',
    /** An approved row is going through the release pipeline. */
    RELEASE_IN_PREPARATION = 'release_in_preparation'
}

export const DraftLockReasonSchema = z.enum(DraftLockReason);
