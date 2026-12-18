import z from 'zod';
import { ReleaseMode, ReleaseModeSchema } from '$plugins/assistants/types/assistant/ReleaseMode';
import { ReviewStage, type Review } from '$plugins/assistants/types/assistant';
import { WireUserSchema, type JsonApiResourceBody } from '../wireFragments';

/**
 * The `assistant-reviews` JSON:API resource: one **submission** of an
 * assistant — its read (wire → domain) and write (domain → wire) mapping.
 *
 * A review row is append-only history; decisions are transitions
 * (`POST …/transitions/{open|approve|deny|cancel|abort}`), so `message` is
 * the only writable attribute. The identity inlines these rows in its
 * `reviews` relationship (`assistants.schema.ts` imports the shape here), and
 * the admin queue lists them (`GET /assistant-reviews`).
 */
export const AssistantReviewWireSchema = z.object({
    id: z.string(),
    status: z.enum(ReviewStage),
    /** The reviewer's global message (denial justification / approval note). */
    message: z.string().nullable().optional(),
    /** The stage the author asked to publish at with this submission. */
    requested_release_stage: ReleaseModeSchema.nullable().optional(),
    submitted_at: z.string().nullable().optional(),
    /** When the decision was made; null until decided. */
    reviewed_at: z.string().nullable().optional(),
    /** Fallback when no explicit submission date exists. */
    created_at: z.string().nullable().optional(),
    updated_at: z.string().nullable().optional()
});
export type AssistantReviewWire = z.infer<typeof AssistantReviewWireSchema>;

/** The review as the resource itself is fetched — its submitted content row rides along when included. */
export const ReviewRowWireSchema = AssistantReviewWireSchema.extend({
    assistant_version: z.object({ id: z.string() }).nullable().optional()
});
export type ReviewRowWire = z.infer<typeof ReviewRowWireSchema>;

/** Wire review row → the domain review (`types/assistant/Review.ts`). */
export function toReview(wire: ReviewRowWire): Review {
    return {
        id: wire.id,
        status: wire.status,
        message: wire.message ?? null,
        requestedReleaseStage: wire.requested_release_stage ?? null,
        submittedAt: wire.submitted_at ?? wire.created_at ?? null,
        reviewedAt: wire.reviewed_at ?? null,
        versionId: wire.assistant_version?.id ?? null
    };
}

/** The message is the review's one writable attribute; a decision is a transition, never a PATCH. */
export function reviewMessageToApi(message: string): JsonApiResourceBody {
    return { type: 'assistant-reviews', attributes: { message } };
}

/**
 * Registered by `AssistantsPlugin.resourceSchemas()`: a decoded review
 * resource validates and arrives as the domain {@link Review}.
 */
const AssistantReviewsSchema: z.ZodType<Review> = ReviewRowWireSchema.transform(toReview);

export default AssistantReviewsSchema;

declare module '$lib/kernel/extendableTypes.js' {
    interface HawkiResourceSchemas {
        'assistant-reviews': Review;
    }
}

// ─────────────────────────────────────────────────────────────────────────
// The admin queue: `GET /assistant-reviews?include=assistant,assistant_version`.
// ─────────────────────────────────────────────────────────────────────────

/** What the queue needs of the reviewed identity: who submitted, and what is live. */
const QueueAssistantWireSchema = z.object({
    id: z.string(),
    handle: z.string().nullable().optional(),
    creator: WireUserSchema.nullable().optional(),
    release: z.object({ release_stage: ReleaseModeSchema.nullable().optional() }).nullable().optional(),
    /** The approved row while a release is being prepared; it belongs to one review only — see `isPreparedRow`. */
    pending_release: z.object({ id: z.string() }).nullable().optional()
});

/** One queue row as the server sends it. */
export const ReviewQueueWireSchema = ReviewRowWireSchema.extend({
    assistant: QueueAssistantWireSchema.nullable().optional(),
    assistant_version: z.object({ id: z.string(), name: z.string().nullable().optional() }).nullable().optional()
});
export type ReviewQueueWire = z.infer<typeof ReviewQueueWireSchema>;

/**
 * Whether the release that is being prepared is the row `rowId` stands for.
 * A review may take back only the release it approved itself, and an
 * identity has at most one prepared row — a later submission's is not an
 * earlier, already released review's to abort.
 */
export function isPreparedRow(preparedId: string | null | undefined, rowId: string | null | undefined): boolean {
    return null != preparedId && null != rowId && preparedId === rowId;
}

/** A submission as the review queue lists it. */
export interface ReviewQueueRow {
    /** The row id the queue's table keys on — the review's. */
    id: string;
    reviewId: string;
    assistantId: string;
    /** The submitted content's name (fallback: the identity's). */
    name: string;
    handle: string | null;
    status: ReviewStage;
    /** The live release's stage; `null` while nothing is released. */
    stage: ReleaseMode | null;
    /** The stage this submission asks for. */
    requestedStage: ReleaseMode | null;
    submittedAt: string | null;
    /** The reviewer's message once there is one. */
    message: string | null;
    /** The content row that was submitted. */
    versionId: string | null;
    /** An approved submission whose release is still being prepared. */
    inPreparation: boolean;
}

export function toQueueRow(wire: ReviewQueueWire): ReviewQueueRow {
    return {
        id: wire.id,
        reviewId: wire.id,
        assistantId: wire.assistant?.id ?? '',
        name: wire.assistant_version?.name ?? '',
        handle: wire.assistant?.handle ?? null,
        status: wire.status,
        stage: wire.assistant?.release?.release_stage ?? null,
        requestedStage: wire.requested_release_stage ?? null,
        submittedAt: wire.submitted_at ?? wire.created_at ?? null,
        message: wire.message ?? null,
        versionId: wire.assistant_version?.id ?? null,
        inPreparation: isPreparedRow(wire.assistant?.pending_release?.id, wire.assistant_version?.id)
    };
}

