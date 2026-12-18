import z from 'zod';
import { ReleaseModeSchema } from './ReleaseMode';
import { ReviewStageSchema } from './ReviewStage';

/**
 * One submission's review row: where it stands and what the reviewer said.
 * The rows of an assistant, newest first, are its review history.
 */
export const ReviewSchema = z.object({
    id: z.string(),
    status: ReviewStageSchema,
    /** The reviewer's global message — a denial's justification (shown verbatim to the creator), or a short approval note. */
    message: z.string().nullable(),
    /** The stage the author asked to publish at with this submission. */
    requestedReleaseStage: ReleaseModeSchema.nullable(),
    submittedAt: z.string().nullable(),
    /** When the decision was made; `null` until the review is approved or denied. */
    reviewedAt: z.string().nullable(),
    /** The content row that was submitted; `null` once that row is gone (a decided review is history). */
    versionId: z.string().nullable()
});

export type Review = z.infer<typeof ReviewSchema>;
