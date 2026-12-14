import z from 'zod';

/**
 * Where a submission stands in the review workflow. Every submission is its
 * own review row; an assistant's rows are its review history.
 *
 * `DENIED` is appealable: the author edits the draft and resubmits, which
 * opens a fresh review row. `CANCELED` is the author's own withdrawal from a
 * review no reviewer has picked up yet.
 *
 * Kept as a TypeScript enum so the members can be used as values in the UI;
 * {@link ReviewStageSchema} is the matching Zod validator.
 */
export enum ReviewStage {
    OPEN = 'open',
    IN_PROGRESS = 'in_progress',
    APPROVED = 'approved',
    DENIED = 'denied',
    CANCELED = 'canceled'
}

export const ReviewStageSchema = z.enum(ReviewStage);
