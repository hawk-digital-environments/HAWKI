import z from 'zod';
import type { ReleaseMode } from '$plugins/assistants/types/assistant/ReleaseMode';
import type { AssistantVersion } from '$plugins/assistants/types/assistant/Version';
import { DraftLockReason, DraftLockReasonSchema, type Review, type ReviewStage } from '$plugins/assistants/types/assistant';
import { ReviewRowWireSchema, isPreparedRow, toReview } from '$plugins/assistants/api/schemas/resources/assistant-reviews.schema.js';
import { WireVersionRowSchema } from '$plugins/assistants/api/schemas/resources/assistants.schema.js';
import { toAssistantVersion } from '$plugins/assistants/api/schemas/resources/assistant-versions.schema.js';
import { WireUserSchema } from '$plugins/assistants/api/schemas/wireFragments.js';

/**
 * Wire schemas for the assistant review admin.
 *
 * The review row itself has one shape everywhere — the resource's own,
 * `api/schemas/resources/assistant-reviews.schema.js` — which this module
 * re-exports for the admin surface. What is declared *here* is the detail
 * read: one review with the reviewed identity and the submitted content row.
 */

export { toQueueRow, type ReviewQueueRow } from '$plugins/assistants/api/schemas/resources/assistant-reviews.schema.js';
export type { Review, ReviewStage, ReleaseMode };

/**
 * The reviewed identity as the detail reads it (`assistant` include): who
 * submitted, what is live, and the sibling submissions for the history.
 */
const ReviewAssistantWireSchema = z.object({
    id: z.string(),
    handle: z.string().nullable().optional(),
    draft_locked: z.boolean().nullable().optional(),
    lock_reason: DraftLockReasonSchema.nullable().optional(),
    created_at: z.string().nullable().optional(),
    updated_at: z.string().nullable().optional(),
    creator: WireUserSchema.nullable().optional(),
    release: WireVersionRowSchema.nullable().optional(),
    pending_release: WireVersionRowSchema.nullable().optional(),
    reviews: z.array(ReviewRowWireSchema).nullable().optional()
});

/** One review of `GET /assistant-reviews/{id}` with its includes. */
export const ReviewDetailWireSchema = ReviewRowWireSchema.extend({
    assistant: ReviewAssistantWireSchema.nullable().optional(),
    assistant_version: WireVersionRowSchema.nullable().optional()
});
export type ReviewDetailWire = z.infer<typeof ReviewDetailWireSchema>;

/**
 * The submitted content row, flattened for the read-only step view
 * (`ReadonlySteps` reads the row's attributes directly); `handle` is the
 * identity's, since a row does not carry one.
 */
export type ReviewTargetWire = z.infer<typeof WireVersionRowSchema> & { handle: string | null };

/** The reviewed identity, mapped. */
export interface ReviewTargetAssistant {
    id: string;
    handle: string | null;
    draftLocked: boolean;
    lockReason: DraftLockReason | null;
    createdAt: string | null;
    creator: { id: string; displayName: string } | null;
    /** The live release row; `null` while nothing is released. */
    release: AssistantVersion | null;
    /** The approved row while a release is being prepared. */
    pendingRelease: AssistantVersion | null;
    /** Every submission of the identity, newest first. */
    reviews: Review[];
}

/** One submission under review, with its context — what the detail pages render. */
export interface ReviewTarget {
    review: Review;
    assistant: ReviewTargetAssistant;
    /** The submitted content; `null` once that row is gone (a decided review is history). */
    submitted: ReviewTargetWire | null;
    /** The release this review approved is the one being prepared — its approval can still be taken back. */
    inPreparation: boolean;
}

function toCreator(wire: z.infer<typeof WireUserSchema> | null | undefined): { id: string; displayName: string } | null {
    return wire ? { id: wire.id, displayName: wire.display_name ?? '' } : null;
}

/** `assistant.reviews` arrives oldest first (the append-only table order). */
function newestFirst(reviews: Review[]): Review[] {
    return [...reviews].sort((a, b) => Number(b.id) - Number(a.id));
}

/** Wire detail → the mapped {@link ReviewTarget}. */
export function toReviewTarget(wire: ReviewDetailWire): ReviewTarget {
    const assistant = wire.assistant;
    const row = wire.assistant_version ?? null;

    return {
        review: toReview(wire),
        assistant: {
            id: assistant?.id ?? '',
            handle: assistant?.handle ?? null,
            draftLocked: assistant?.draft_locked ?? false,
            lockReason: assistant?.draft_locked ? (assistant.lock_reason ?? DraftLockReason.REVIEW_PENDING) : null,
            createdAt: assistant?.created_at ?? null,
            creator: toCreator(assistant?.creator),
            release: assistant?.release ? toAssistantVersion(assistant.release) : null,
            pendingRelease: assistant?.pending_release ? toAssistantVersion(assistant.pending_release) : null,
            reviews: newestFirst((assistant?.reviews ?? []).map(toReview))
        },
        submitted: row ? { ...row, handle: assistant?.handle ?? null } : null,
        inPreparation: isPreparedRow(assistant?.pending_release?.id, row?.id)
    };
}

/**
 * Verdict of `GET /assistant-reviews/actions/permissions`: the class-level
 * ability probe in the action-links ALLOWED/DENIED vocabulary. Drives the
 * admin surface's visibility; the per-review policies stay the boundary.
 */
export const ReviewPermissionsWireSchema = z.object({
    updateAny: z.enum(['ALLOWED', 'DENIED'])
});
export type ReviewPermissionsWire = z.infer<typeof ReviewPermissionsWireSchema>;

/** The probe's response body (plain JSON, not a JSON:API document). */
export const ReviewPermissionsBodySchema = z.object({
    data: ReviewPermissionsWireSchema
});
export type ReviewPermissionsBody = z.infer<typeof ReviewPermissionsBodySchema>;
