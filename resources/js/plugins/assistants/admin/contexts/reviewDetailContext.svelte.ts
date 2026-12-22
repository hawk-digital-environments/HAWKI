import {createStableContext} from '$lib/utils/stableContext.js';
import {getReviewTarget, startReview, submitReviewDecision} from '../api/reviewClient.js';
import {postReviewTransition} from '$plugins/assistants/api/resources/assistantsClient.js';
import type {ReviewTarget} from '../api/schemas.js';
import {ReviewStage} from '$plugins/assistants/types/assistant/ReviewStage.js';
import {ReviewTransition} from '$plugins/assistants/types/assistant/ReviewTransition.js';
import {ApiError} from '$plugins/assistants/api/errors.js';
import type {ToastContext} from '$lib/components/ui/toast/ToastContext.svelte.js';
import type {RouterHandle} from '$lib/components/ui/routing/index.js';
import type {Translator} from '$lib/kernel/localization/translator.js';

/** The decisions a submission in review takes; each is a transition on its row. */
export type ReviewDecisionStatus = ReviewStage.APPROVED | ReviewStage.DENIED;

/**
 * The review detail's shared state, owned by the `/:reviewId` layout so both
 * step pages (Changes, Review) and the step footer see one fetch and one
 * decision flow: the reason text, `start()`, `abort()` and `decide()` live
 * here because the primary actions sit in the footer while the reason field
 * and the decision cards sit in the Review step's content. Created via
 * {@link createReviewDetailContext} in the layout; consumers read it through
 * {@link useReviewDetailContext}.
 */
export class ReviewDetailContext {
    public readonly target = $state<{value: ReviewTarget | null}>({value: null});
    public loading = $state(true);
    public error = $state<string | null>(null);
    public forbidden = $state(false);

    /** The reviewer's message: required for a denial, an optional note otherwise. */
    public reason = $state('');
    /** Set when a submit was attempted without the required reason. */
    public reasonError = $state(false);
    public deciding = $state(false);

    /** Reason input from the Review step; typing clears the required error. */
    public setReason(value: string): void {
        this.reason = value;
        this.reasonError = false;
    }

    /** The decision card picked on the Review step; null until chosen. */
    public selectedDecision = $state<ReviewDecisionStatus | null>(null);

    public constructor(
        private readonly toast: ToastContext,
        private readonly translate: Translator['translate'],
        private readonly router: RouterHandle
    ) {
    }

    public async load(reviewId: string, signal?: AbortSignal): Promise<void> {
        this.loading = true;
        this.error = null;
        this.forbidden = false;
        try {
            this.target.value = await getReviewTarget(reviewId, signal);
        } catch (err) {
            if (err instanceof DOMException && err.name === 'AbortError') return;
            const apiError = ApiError.from(err);
            if (apiError.status === 403) {
                this.forbidden = true;
            } else {
                this.error = apiError.userMessage;
            }
        } finally {
            this.loading = false;
        }
    }

    /** The submission under review, as far as this flow is concerned. */
    private get reviewId(): string | null {
        return this.target.value?.review.id ?? null;
    }

    private async run(request: (reviewId: string) => Promise<void>, done: () => void): Promise<boolean> {
        const reviewId = this.reviewId;
        if (!reviewId) return false;
        this.deciding = true;
        try {
            await request(reviewId);
            done();
            return true;
        } catch (err) {
            this.toast.error(`${this.translate('assistants.admin.detail.toast.failed')} ${ApiError.from(err).userMessage}`);
            return false;
        } finally {
            this.deciding = false;
        }
    }

    /** Take an open submission into review (`open → in_progress`); the decision cards follow. */
    public async start(): Promise<boolean> {
        return this.run(
            async (reviewId) => {
                await startReview(reviewId);
                await this.load(reviewId);
            },
            () => this.toast.success(this.translate('assistants.admin.detail.toast.open'))
        );
    }

    /**
     * Withdraw an approval while the release is still being prepared
     * (`approved → in_progress`): the prepared release is dropped and the
     * submission is back in review.
     */
    public async abort(): Promise<boolean> {
        return this.run(
            async (reviewId) => {
                await postReviewTransition(reviewId, ReviewTransition.ABORT);
                await this.load(reviewId);
            },
            () => this.toast.success(this.translate('assistants.admin.detail.toast.abort'))
        );
    }

    /** Decide a submission that is in review; on success the flow returns to the queue. */
    public async decide(status: ReviewDecisionStatus): Promise<void> {
        if (!this.reviewId) return;
        this.deciding = true;
        try {
            await submitReviewDecision(this.reviewId, {status, message: this.reason.trim() || undefined});
            this.toast.success(this.translate(`assistants.admin.detail.toast.${status}`));
            await this.router.goToRoute('admin.assistants.index');
        } catch (err) {
            this.toast.error(`${this.translate('assistants.admin.detail.toast.failed')} ${ApiError.from(err).userMessage}`);
        } finally {
            this.deciding = false;
        }
    }

    /** Execute the picked decision card; a denial needs a reason. */
    public async submit(): Promise<void> {
        if (null === this.selectedDecision) return;
        if (ReviewStage.DENIED === this.selectedDecision && '' === this.reason.trim()) {
            // The Review step's reason field shows the inline required error
            // and takes focus (see ReviewDecide).
            this.reasonError = true;
            return;
        }

        await this.decide(this.selectedDecision);
    }
}

const [get, set] = createStableContext<ReviewDetailContext>('hawki.assistants.review-detail');

/** Returns the review detail state published by the `/:reviewId` layout. */
export function useReviewDetailContext(): ReviewDetailContext {
    const context = get();
    if (!context) {
        throw new Error('No ReviewDetailContext found in the Svelte context tree.');
    }

    return context;
}

export function createReviewDetailContext(
    toast: ToastContext,
    translate: Translator['translate'],
    router: RouterHandle
): ReviewDetailContext {
    const context = new ReviewDetailContext(toast, translate, router);
    set(context);

    return context;
}

/**
 * The submission currently open in the detail flow. Module state like the
 * builder's `builderProgress`: surfaces outside the layout's subtree (the
 * admin sidebar's step list) need the id for navigation without reaching
 * into the context tree.
 */
export const currentReview = $state<{reviewId: string | null}>({reviewId: null});
