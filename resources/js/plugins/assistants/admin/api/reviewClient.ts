import {useApp} from '$lib/app/hooks/useApp.svelte.js';
import {logApiError} from '$plugins/assistants/api/errors.js';
import {
    postReviewTransition,
    unpublishAssistant,
    updateReviewMessage
} from '$plugins/assistants/api/resources/assistantsClient.js';
import {ReviewQueueWireSchema} from '$plugins/assistants/api/schemas/resources/assistant-reviews.schema.js';
import {ReviewStage, ReviewTransition} from '$plugins/assistants/types/assistant';
import {
    ReviewDetailWireSchema,
    ReviewPermissionsBodySchema,
    toQueueRow,
    toReviewTarget,
    type ReviewQueueRow
} from './schemas.js';

/**
 * Thin client over the review workflow's JSON:API surface:
 *
 * - queue: `GET /assistant-reviews?filter[status]=…&include=assistant,assistant_version`
 * - target: `GET /assistant-reviews/{id}?include=assistant…,assistant_version…`
 * - decisions: `POST /assistant-reviews/{id}/transitions/{open|approve|deny|cancel|abort}`
 * - permissions: `GET /assistant-reviews/actions/permissions` (visibility probe)
 *
 * The transitions themselves live with the other assistant clients
 * (`api/resources/assistantsClient.ts`) — the creator's publish page withdraws
 * a submission through the same call — and are re-exported here for the admin
 * pages.
 */

const REVIEWS = 'assistant-reviews';

export type { ReviewQueueRow, ReviewStage };
export { postReviewTransition, unpublishAssistant, updateReviewMessage, ReviewTransition };

export interface ReviewQueuePage {
    rows: ReviewQueueRow[];
    total: number;
}

/**
 * One queue page. A `null` status omits the filter — every accessible
 * review, mixed ("All" tab).
 */
export async function listReviewQueue(
    status: ReviewStage | null,
    page: {number: number; size: number},
    signal?: AbortSignal
): Promise<ReviewQueuePage> {
    const app = useApp();
    const raw = await app.restApi.getResourceCollection(REVIEWS, {
        query: {
            ...(null !== status ? {filter: {status}} : {}),
            include: ['assistant.creator', 'assistant.release', 'assistant.pending_release', 'assistant_version'],
            page,
            sort: ['-created_at']
        },
        signal,
        validateSchema: false
    });

    const reviews = ReviewQueueWireSchema.array().parse(Array.from(raw));
    return {
        rows: reviews.map(toQueueRow),
        total: raw._pagination?.itemCount ?? reviews.length
    };
}

/** The content of the submitted row, addressed below `assistant_version`. */
const SUBMITTED_ROW_INCLUDES = [
    'assistant_category',
    'assistant_avatar',
    'assistant_attachments',
    'assistant_tags',
    'assistant_user_prompts',
    'assistant_setting_values.setting',
    'ai_tools'
];

/**
 * One submission with everything the review detail renders: the submitted
 * content row, the identity (creator, live release, prepared release) and
 * the sibling submissions for the history.
 */
export async function getReviewTarget(reviewId: string, signal?: AbortSignal) {
    const app = useApp();
    const raw = await app.restApi.getResource(REVIEWS, reviewId, {
        query: {
            include: [
                'assistant',
                'assistant.creator',
                'assistant.release',
                'assistant.pending_release',
                'assistant.reviews',
                ...SUBMITTED_ROW_INCLUDES.map((path) => `assistant_version.${path}`)
            ]
        },
        signal,
        validateSchema: false
    });

    return toReviewTarget(ReviewDetailWireSchema.parse(raw));
}

/** A reviewer's decision: the transition, with the message a denial needs. */
export type ReviewDecision = {
    status: Extract<ReviewStage, 'approved' | 'denied'>;
    /** Required for denials; an optional note on an approval. */
    message?: string;
};

/**
 * Decides a submission that is in review. A denial is always two requests —
 * the message is written first, then the transition — so the justification
 * is on the row before the creator is told; an approval sends its optional
 * note the same way.
 */
export async function submitReviewDecision(reviewId: string, decision: ReviewDecision): Promise<void> {
    const message = decision.message?.trim();
    if (message) {
        await updateReviewMessage(reviewId, message);
    }
    await postReviewTransition(reviewId, ReviewStage.APPROVED === decision.status ? ReviewTransition.APPROVE : ReviewTransition.DENY);
}

/** Takes an open submission into review (`open → in_progress`). */
export async function startReview(reviewId: string): Promise<void> {
    await postReviewTransition(reviewId, ReviewTransition.OPEN);
}

/**
 * May the signed-in user decide reviews at all — the class-level
 * `updateAny` verdict. Visibility only; per-review decisions stay governed
 * by the resource policies.
 */
export async function mayDecideReviews(signal?: AbortSignal): Promise<boolean> {
    const app = useApp();
    try {
        const body = await app.restApi.getFromResourceAction(REVIEWS, 'actions/permissions', {
            signal,
            schema: ReviewPermissionsBodySchema
        });
        return body.data.updateAny === 'ALLOWED';
    } catch (err) {
        throw logApiError('mayDecideReviews', err);
    }
}
