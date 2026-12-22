/**
 * The transitions a review row can take — the names of the data-less
 * `POST …/transitions/{transition}` routes (`AssistantReviewTransition` on the
 * backend). Who may trigger which is the server's call.
 *
 * Kept as a TypeScript enum so the members can be used as values (like
 * {@link ReviewStage}). There is no wire validator: transitions are only ever
 * sent, never parsed.
 */
export enum ReviewTransition {
    /** A reviewer takes an open submission into review. */
    OPEN = 'open',
    APPROVE = 'approve',
    DENY = 'deny',
    /** The author withdraws a submission no reviewer has picked up yet. */
    CANCEL = 'cancel',
    /** A reviewer takes an approval back while its release is still prepared. */
    ABORT = 'abort'
}
