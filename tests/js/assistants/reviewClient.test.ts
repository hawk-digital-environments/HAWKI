import assert from 'node:assert/strict';
import {test} from 'node:test';
import {setHawkiApp} from '../../../resources/js/legacy/legacy.js';
import type {RestApi} from '../../../resources/js/kernel/api/RestApi.js';
import {
    toQueueRow,
    toReviewTarget,
    ReviewDetailWireSchema
} from '../../../resources/js/plugins/assistants/admin/api/schemas.js';
import {ReviewQueueWireSchema} from '../../../resources/js/plugins/assistants/api/schemas/resources/assistant-reviews.schema.js';
import {
    getReviewTarget,
    listReviewQueue,
    mayDecideReviews,
    startReview,
    submitReviewDecision
} from '../../../resources/js/plugins/assistants/admin/api/reviewClient.js';
import {mayReviewAssistants, probeReviewPermission} from '../../../resources/js/plugins/assistants/admin/reviewPermission.svelte.js';
import {ReviewStage} from '../../../resources/js/plugins/assistants/types/assistant/ReviewStage.js';
import {ReleaseMode} from '../../../resources/js/plugins/assistants/types/assistant/ReleaseMode.js';

/**
 * Fake RestApi: records every call and answers from a mutable handler map.
 * Installed once per process (`setHawkiApp` refuses a second set); tests
 * swap the handlers they need. The review client resolves its app through
 * the legacy global fallback (`setHawkiApp`), which is exactly how it
 * behaves outside a component tree.
 */
// eslint-disable-next-line @typescript-eslint/no-explicit-any -- typed loosely on purpose: the fakes only record calls.
const handlers: Record<string, ((...args: any[]) => any) | undefined> = {};
const calls: Array<{method: string; resourceType?: string; id?: string; options?: any; action?: string; body?: unknown; attributes?: unknown}> = [];
setHawkiApp({
    // A partial RestApi fake: it only records calls and answers from the handler map.
    restApi: {
        getResourceCollection: async (resourceType: string, options: unknown) => {
            calls.push({method: 'getResourceCollection', resourceType, options});
            return handlers.getResourceCollection?.(options);
        },
        getResource: async (resourceType: string, id: string, options: unknown) => {
            calls.push({method: 'getResource', resourceType, id, options});
            return handlers.getResource?.(id, options);
        },
        updateResource: async (resourceType: string, id: string, attributes: unknown, options: unknown) => {
            calls.push({method: 'updateResource', resourceType, id, attributes, options});
            return handlers.updateResource?.(resourceType, id, attributes) ?? {};
        },
        postToResourceAction: async (resourceType: string, action: string, body: unknown, options?: unknown) => {
            calls.push({method: 'postToResourceAction', resourceType, action, body, options});
            return handlers.postToResourceAction?.(resourceType, action, body) ?? {};
        },
        getFromResourceAction: async (resourceType: string, action: string, options: unknown) => {
            calls.push({method: 'getFromResourceAction', resourceType, action, options});
            return handlers.getFromResourceAction?.(action);
        }
    } as unknown as RestApi
} as never);

/** Replaces the handlers and clears the call log; returns the log. */
function installRestApi(next: Record<string, any>) {
    for (const key of Object.keys(handlers)) {
        delete handlers[key];
    }
    Object.assign(handlers, next);
    calls.length = 0;
    return calls;
}

const detailWire = () => ({
    id: '77',
    status: 'in_progress',
    message: null,
    requested_release_stage: 'organizational',
    submitted_at: '2026-12-05T10:00:00Z',
    reviewed_at: null,
    created_at: '2026-12-05T09:00:00Z',
    assistant_version: {
        id: '11',
        release_state: 'draft',
        version: 2,
        release_stage: 'draft',
        release_note: 'Second attempt',
        warning: null,
        published_at: null,
        draft_locked: true,
        name: 'Submitted name',
        system_prompt: 'Submitted prompt',
        assistant_user_prompts: [{id: '1', text: 'Hi'}]
    },
    assistant: {
        id: '10',
        handle: 'my-assistant',
        draft_locked: true,
        lock_reason: 'review_pending',
        created_at: '2026-11-01T10:00:00Z',
        creator: {id: '5', display_name: 'Ada'},
        release: {id: '12', release_state: 'release', version: 1, release_stage: 'private', release_note: null, warning: null, published_at: '2026-11-02T10:00:00Z', draft_locked: true},
        pending_release: null,
        reviews: [
            {id: '40', status: 'denied', message: 'Too vague', reviewed_at: '2026-11-20T10:00:00Z'},
            {id: '77', status: 'in_progress', requested_release_stage: 'organizational'}
        ]
    }
});

test('schemas: a review row parses on its own', () => {
    const row = ReviewQueueWireSchema.parse({id: '77', status: 'open', created_at: '2026-12-05T09:00:00Z'});

    assert.equal(row.status, ReviewStage.OPEN);
});

test('schemas: a queue row maps its submission, the identity and the live stage', () => {
    const row = toQueueRow(
        ReviewQueueWireSchema.parse({
            id: '77',
            status: 'approved',
            requested_release_stage: 'organizational',
            submitted_at: '2026-12-05T10:00:00Z',
            message: null,
            assistant_version: {id: '11', name: 'Submitted name'},
            assistant: {
                id: '10',
                handle: 'my-assistant',
                release: {release_stage: 'private'},
                pending_release: {id: '11'}
            }
        })
    );

    assert.equal(row.id, '77');
    assert.equal(row.reviewId, '77');
    assert.equal(row.assistantId, '10');
    assert.equal(row.name, 'Submitted name');
    assert.equal(row.handle, 'my-assistant');
    assert.equal(row.stage, ReleaseMode.PRIVATE);
    assert.equal(row.requestedStage, ReleaseMode.ORGANIZATIONAL);
    assert.equal(row.submittedAt, '2026-12-05T10:00:00Z');
    assert.equal(row.versionId, '11');
    assert.equal(row.inPreparation, true);
});

test('schemas: only the review whose own row is the prepared one is in preparation', () => {
    // One identity, two submissions: the earlier review's release is live, the later one is being prepared.
    const assistant = {id: '10', handle: 'my-assistant', release: {release_stage: 'organizational'}, pending_release: {id: '15'}};

    const earlier = toQueueRow(ReviewQueueWireSchema.parse({id: '4', status: 'approved', assistant_version: {id: '12'}, assistant}));
    const later = toQueueRow(ReviewQueueWireSchema.parse({id: '5', status: 'approved', assistant_version: {id: '15'}, assistant}));

    assert.equal(earlier.inPreparation, false);
    assert.equal(later.inPreparation, true);
});

test('schemas: the review target is in preparation only while its own row is the prepared one', () => {
    const wire = detailWire();
    const prepared = (id: string) => ({...wire.assistant_version, id});
    const target = (pending: object) => toReviewTarget(
        ReviewDetailWireSchema.parse({...wire, status: 'approved', assistant: {...wire.assistant, pending_release: pending}})
    );

    assert.equal(target(prepared('11')).inPreparation, true);
    // The identity is preparing a later submission's release — not this review's.
    assert.equal(target(prepared('15')).inPreparation, false);
});

test('schemas: a queue row without includes still maps', () => {
    const row = toQueueRow(ReviewQueueWireSchema.parse({id: '77', status: 'open'}));

    assert.equal(row.assistantId, '');
    assert.equal(row.name, '');
    assert.equal(row.stage, null);
    assert.equal(row.inPreparation, false);
});

test('schemas: the review target maps the submitted row, the identity and the newest-first history', () => {
    const target = toReviewTarget(ReviewDetailWireSchema.parse(detailWire()));

    assert.equal(target.review.id, '77');
    assert.equal(target.review.status, ReviewStage.IN_PROGRESS);
    assert.equal(target.review.versionId, '11');
    assert.equal(target.assistant.id, '10');
    assert.equal(target.assistant.draftLocked, true);
    assert.equal(target.assistant.lockReason, 'review_pending');
    assert.equal(target.assistant.creator?.displayName, 'Ada');
    assert.equal(target.assistant.release?.releaseStage, ReleaseMode.PRIVATE);
    assert.equal(target.assistant.pendingRelease, null);
    assert.deepEqual(target.assistant.reviews.map((review) => review.id), ['77', '40']);
    // The submitted content row, flattened for the read-only step view; the handle is the identity's.
    assert.equal(target.submitted?.name, 'Submitted name');
    assert.equal(target.submitted?.release_note, 'Second attempt');
    assert.equal(target.submitted?.handle, 'my-assistant');
});

test('schemas: a decided review whose row is gone maps without submitted content', () => {
    // The same identity, but this is its older, decided row — and the row it submitted is gone.
    const target = toReviewTarget(
        ReviewDetailWireSchema.parse({...detailWire(), id: '40', status: 'denied', message: 'Too vague', assistant_version: null})
    );

    assert.equal(target.submitted, null);
    assert.equal(target.review.message, 'Too vague');
    assert.equal(target.assistant.reviews.length, 2);
});

test('client: listReviewQueue queries by status with the queue includes, newest first', async () => {
    const log = installRestApi({
        getResourceCollection: () =>
            Object.assign(
                [
                    ReviewQueueWireSchema.parse({
                        id: '77',
                        status: 'in_progress',
                        assistant: {id: '10', release: {release_stage: 'private'}},
                        assistant_version: {id: '11', name: 'Submitted name'}
                    })
                ],
                {_pagination: {itemCount: 41}}
            )
    });

    const page = await listReviewQueue(ReviewStage.IN_PROGRESS, {number: 2, size: 25});

    assert.equal(log[0]?.resourceType, 'assistant-reviews');
    assert.deepEqual(log[0]?.options.query.filter, {status: 'in_progress'});
    assert.deepEqual(log[0]?.options.query.include, ['assistant.creator', 'assistant.release', 'assistant.pending_release', 'assistant_version']);
    assert.deepEqual(log[0]?.options.query.page, {number: 2, size: 25});
    assert.deepEqual(log[0]?.options.query.sort, ['-created_at']);
    assert.equal(log[0]?.options.validateSchema, false);
    assert.equal(page.total, 41);
    assert.equal(page.rows[0]?.name, 'Submitted name');
});

test('client: a null status omits the filter — the All tab', async () => {
    const log = installRestApi({getResourceCollection: () => []});

    await listReviewQueue(null, {number: 1, size: 25});

    assert.equal('filter' in (log[0]?.options.query ?? {}), false);
});

test('client: getReviewTarget reads the review with the submitted row and the identity', async () => {
    const log = installRestApi({getResource: () => detailWire()});

    const target = await getReviewTarget('77');

    assert.equal(log[0]?.resourceType, 'assistant-reviews');
    assert.equal(log[0]?.id, '77');
    const include: string[] = log[0]?.options.query.include;
    assert.ok(include.includes('assistant'));
    assert.ok(include.includes('assistant.creator'));
    assert.ok(include.includes('assistant.release'));
    assert.ok(include.includes('assistant.pending_release'));
    assert.ok(include.includes('assistant.reviews'));
    assert.ok(include.includes('assistant_version.assistant_user_prompts'));
    assert.ok(include.includes('assistant_version.assistant_setting_values.setting'));
    assert.equal(log[0]?.options.validateSchema, false);
    assert.equal(target.submitted?.system_prompt, 'Submitted prompt');
});

test('client: a denial is two requests — the message first, then the transition', async () => {
    const log = installRestApi({
        postToResourceAction: (resourceType: string, action: string) => ({data: {id: '77', status: 'denied', assistant_version: {id: '11'}}})
    });

    await submitReviewDecision('77', {status: ReviewStage.DENIED, message: '  Too vague  '});

    assert.equal(log.length, 2);
    assert.deepEqual(
        {method: log[0]?.method, resourceType: log[0]?.resourceType, id: log[0]?.id, attributes: log[0]?.attributes},
        {method: 'updateResource', resourceType: 'assistant-reviews', id: '77', attributes: {message: 'Too vague'}}
    );
    assert.deepEqual(
        {method: log[1]?.method, resourceType: log[1]?.resourceType, action: log[1]?.action},
        {method: 'postToResourceAction', resourceType: 'assistant-reviews', action: '77/transitions/deny?include=assistant_version'}
    );
});

test('client: an approval without a note is the transition alone', async () => {
    const log = installRestApi({postToResourceAction: () => ({data: {id: '77', status: 'approved'}})});

    await submitReviewDecision('77', {status: ReviewStage.APPROVED});

    assert.equal(log.length, 1);
    assert.equal(log[0]?.action, '77/transitions/approve?include=assistant_version');
});

test('client: taking a submission into review is the open transition', async () => {
    const log = installRestApi({postToResourceAction: () => ({data: {id: '77', status: 'in_progress'}})});

    await startReview('77');

    assert.equal(log[0]?.action, '77/transitions/open?include=assistant_version');
    assert.equal(log[0]?.resourceType, 'assistant-reviews');
});

test('client: mayDecideReviews probes the class-level updateAny verdict', async () => {
    installRestApi({getFromResourceAction: () => ({data: {updateAny: 'ALLOWED'}})});

    assert.equal(await mayDecideReviews(), true);
});

test('client: a denied updateAny verdict maps to false', async () => {
    installRestApi({getFromResourceAction: () => ({data: {updateAny: 'DENIED'}})});

    assert.equal(await mayDecideReviews(), false);
});

test('store: probing stores the verdict once; unauthenticated apps never probe', async () => {
    const log = installRestApi({
        getFromResourceAction: () => ({data: {updateAny: 'ALLOWED'}})
    });
    const tick = () => new Promise(resolve => setImmediate(resolve));

    assert.equal(mayReviewAssistants(), null);

    probeReviewPermission({connection: {isAuthenticated: false}} as never);
    await tick();
    assert.equal(log.length, 0);
    assert.equal(mayReviewAssistants(), null);

    probeReviewPermission({connection: {isAuthenticated: true}} as never);
    await tick();
    assert.equal(log.length, 1);
    assert.equal(mayReviewAssistants(), true);

    // Idempotent per session: a second probe does not refetch.
    probeReviewPermission({connection: {isAuthenticated: true}} as never);
    await tick();
    assert.equal(log.length, 1);
});
