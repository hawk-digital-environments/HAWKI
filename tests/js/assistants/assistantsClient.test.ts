import assert from 'node:assert/strict';
import {test} from 'node:test';
import {setHawkiApp} from '../../../resources/js/legacy/legacy.js';
import type {RestApi} from '../../../resources/js/kernel/api/RestApi.js';
import AssistantsSchema, {
    createEmptyAssistant
} from '../../../resources/js/plugins/assistants/api/schemas/resources/assistants.schema.js';
import {ReleaseMode} from '../../../resources/js/plugins/assistants/types/assistant/ReleaseMode.js';
import {ReviewStage} from '../../../resources/js/plugins/assistants/types/assistant/ReviewStage.js';
import {ReviewTransition} from '../../../resources/js/plugins/assistants/types/assistant/ReviewTransition.js';
import {
    abortRelease,
    blockUser,
    createAssistantPrompts,
    createDraft,
    deleteAssistant,
    discardDraft,
    listSubmissionBlocks,
    postReviewTransition,
    removeAssistantPrompts,
    requestAssistantRelease,
    setWarning,
    unblockUser,
    unpublishAssistant,
    updateAssistant,
    updateAssistantSetting,
    updateAssistantVersion,
    updateReviewMessage
} from '../../../resources/js/plugins/assistants/api/resources/assistantsClient.js';

/**
 * Fake RestApi: records every call and answers from a mutable handler map.
 * Action calls run the caller's `beforeSchema`/`schema` exactly like the real
 * `fetch` does, so the tests see the mapped value the callers get.
 */
// eslint-disable-next-line @typescript-eslint/no-explicit-any -- typed loosely on purpose: the fakes only record calls.
const handlers: Record<string, ((...args: any[]) => any) | undefined> = {};
const calls: Array<Record<string, unknown>> = [];
setHawkiApp({
    restApi: {
        getResource: async (resourceType: string, id: string, options: any) => {
            calls.push({method: 'getResource', resourceType, id, options});
            const raw = handlers.getResource?.(resourceType, id, options);
            return options?.validateSchema === false ? raw : AssistantsSchema.parse(raw);
        },
        getResourceCollection: async (resourceType: string, options: any) => {
            calls.push({method: 'getResourceCollection', resourceType, options});
            return handlers.getResourceCollection?.(resourceType, options) ?? [];
        },
        createResource: async (resourceType: string, attributes: unknown, options: unknown) => {
            calls.push({method: 'createResource', resourceType, attributes, options});
            return handlers.createResource?.(resourceType, attributes, options) ?? {};
        },
        updateResource: async (resourceType: string, id: string, attributes: unknown, options: unknown) => {
            calls.push({method: 'updateResource', resourceType, id, attributes, options});
            return handlers.updateResource?.(resourceType, id, attributes) ?? {};
        },
        deleteResource: async (resourceType: string, id: string) => {
            calls.push({method: 'deleteResource', resourceType, id});
            return handlers.deleteResource?.(resourceType, id);
        },
        postToResourceAction: async (resourceType: string, action: string, body: unknown, options: any) => {
            calls.push({method: 'postToResourceAction', resourceType, action, body, options});
            // Exactly the real `fetch` pipeline: the JSON:API document the
            // transport delivers is decoded, then validated against the caller's schema.
            const document = handlers.postToResourceAction?.(resourceType, action, body) ?? {};
            const decoded = options?.beforeSchema ? options.beforeSchema(document) : document;
            return options?.schema ? options.schema.parse(decoded) : decoded;
        },
        fetch: async (path: string, options: any) => {
            calls.push({method: 'fetch', path, options});
            return options?.schema ? options.schema.parse({data: []}) : {};
        }
    } as unknown as RestApi
} as never);

function install(next: Record<string, any>) {
    for (const key of Object.keys(handlers)) {
        delete handlers[key];
    }
    Object.assign(handlers, next);
    calls.length = 0;
    return calls;
}

/** The raw JSON:API document the server answers a release action with: the draft locked, a prepared release. */
const afterPrivateRelease = () => ({
    data: {
        id: '10',
        type: 'assistants',
        attributes: {
            handle: 'my-assistant',
            draft_locked: true,
            lock_reason: 'release_in_preparation',
            created_at: '2026-12-01T10:00:00Z',
            updated_at: '2026-12-02T10:00:00Z'
        },
        relationships: {
            pending_release: {data: {id: '13', type: 'assistant-versions'}}
        }
    },
    included: [
        {id: '13', type: 'assistant-versions', attributes: {release_state: 'approved', version: 2, release_stage: 'private'}}
    ]
});

/** A raw review document — a transition's answer. */
const reviewDocument = (status: string, withVersion = true) => ({
    data: {
        id: '77',
        type: 'assistant-reviews',
        attributes: {status},
        ...(withVersion ? {relationships: {assistant_version: {data: {id: '11', type: 'assistant-versions'}}}} : {})
    }
});

test('client: the content PATCH addresses the draft row', async () => {
    const log = install({updateResource: () => ({id: '11'})});

    const row = await updateAssistantVersion('11', {
        type: 'assistant-versions',
        id: '11',
        attributes: {name: 'Renamed'},
        relationships: {assistant_tags: {data: [{type: 'assistant-tags', id: '5'}]}}
    });

    assert.deepEqual(
        {method: log[0]?.method, resourceType: log[0]?.resourceType, id: log[0]?.id, attributes: log[0]?.attributes, relationships: (log[0]?.options as any)?.relationships},
        {method: 'updateResource', resourceType: 'assistant-versions', id: '11', attributes: {name: 'Renamed'}, relationships: {assistant_tags: {data: [{type: 'assistant-tags', id: '5'}]}}}
    );
    assert.equal(row.id, '11');
});

test('client: the identity PATCH addresses the assistant', async () => {
    const log = install({updateResource: () => ({id: '10', handle: 'fresh'})});

    await updateAssistant('10', {type: 'assistants', id: '10', attributes: {handle: 'fresh'}});

    assert.deepEqual(
        {method: log[0]?.method, resourceType: log[0]?.resourceType, id: log[0]?.id, attributes: log[0]?.attributes},
        {method: 'updateResource', resourceType: 'assistants', id: '10', attributes: {handle: 'fresh'}}
    );
});

test('client: a release posts the stage and the trimmed note, and answers with the mapped identity', async () => {
    const log = install({postToResourceAction: () => afterPrivateRelease()});

    const assistant = await requestAssistantRelease('10', ReleaseMode.PRIVATE, '  Fixed the greeting  ');

    const call = log[0]!;
    assert.equal(call.resourceType, 'assistants');
    assert.ok(String(call.action).startsWith('10/actions/release?include='));
    assert.ok(String(call.action).includes(encodeURIComponent('draft.assistant_setting_values.setting')));
    assert.deepEqual(call.body, {data: {type: 'assistants', attributes: {release_stage: 'private', note: 'Fixed the greeting'}}});
    // The caller gets the identity as the server holds it now.
    assert.equal(assistant.id, '10');
    assert.equal(assistant.draftLocked, true);
    assert.equal(assistant.lockReason, 'release_in_preparation');
    assert.equal(assistant.pendingRelease?.id, '13');
});

test('client: a blank release note is left out of the body', async () => {
    const log = install({postToResourceAction: () => afterPrivateRelease()});

    await requestAssistantRelease('10', ReleaseMode.ORGANIZATIONAL, '   ');

    assert.deepEqual((log[0]?.body as any).data.attributes, {release_stage: 'organizational'});
});

test('client: creating a draft posts an empty row related to the assistant', async () => {
    const log = install({createResource: () => ({id: '11', release_state: 'draft', version: 0, release_stage: 'draft'})});

    const id = await createDraft('10');

    assert.equal(id, '11');
    assert.equal(log[0]?.resourceType, 'assistant-versions');
    assert.deepEqual(log[0]?.attributes, {});
    assert.deepEqual((log[0]?.options as any).relationships, {assistant: {data: {type: 'assistants', id: '10'}}});
});

test('client: discarding a draft deletes the row, deleting an assistant the identity', async () => {
    const log = install({});

    await discardDraft('11');
    await deleteAssistant('10');

    assert.deepEqual(log.map((call) => [call.method, call.resourceType, call.id]), [
        ['deleteResource', 'assistant-versions', '11'],
        ['deleteResource', 'assistants', '10']
    ]);
});

test('client: the warning is written on the release row, a blank one as null', async () => {
    const log = install({});

    await setWarning('12', 'Known problem');
    await setWarning('12', null);

    assert.deepEqual(log.map((call) => [call.resourceType, call.id, call.attributes]), [
        ['assistant-versions', '12', {warning: 'Known problem'}],
        ['assistant-versions', '12', {warning: null}]
    ]);
});

test('client: unpublish and abort-release post their actions on the identity', async () => {
    const log = install({});

    await unpublishAssistant('10', ' against policy ');
    await abortRelease('10');

    assert.equal(log[0]?.action, '10/actions/unpublish');
    assert.deepEqual(log[0]?.body, {data: {type: 'assistants', attributes: {note: 'against policy'}}});
    assert.equal(log[1]?.action, '10/actions/abort-release');
    assert.deepEqual(log[1]?.body, {data: {type: 'assistants', id: '10'}});
});

test('client: a review transition posts to the transition and answers with the mapped review', async () => {
    const log = install({
        postToResourceAction: () => reviewDocument('in_progress')
    });

    const review = await postReviewTransition('77', ReviewTransition.OPEN);

    assert.equal(log[0]?.resourceType, 'assistant-reviews');
    assert.equal(log[0]?.action, '77/transitions/open?include=assistant_version');
    assert.deepEqual(log[0]?.body, {});
    assert.equal(review.status, ReviewStage.IN_PROGRESS);
    assert.equal(review.versionId, '11');
});

test('client: cancelling a submission is the cancel transition', async () => {
    const log = install({postToResourceAction: () => reviewDocument('canceled', false)});

    const review = await postReviewTransition('77', ReviewTransition.CANCEL);

    assert.equal(log[0]?.action, '77/transitions/cancel?include=assistant_version');
    assert.equal(review.status, ReviewStage.CANCELED);
});

test('client: the reviewer message is the review resource\'s one writable attribute', async () => {
    const log = install({});

    await updateReviewMessage('77', 'Too vague');

    assert.equal(log[0]?.resourceType, 'assistant-reviews');
    assert.equal(log[0]?.id, '77');
    assert.deepEqual(log[0]?.attributes, {message: 'Too vague'});
});

test('client: starter prompts and settings are written against the draft row', async () => {
    const wireRow = (include: string) => ({id: '11', assistant_user_prompts: [{id: '1', text: 'Hi'}]});
    const log = install({
        getResource: () => wireRow(''),
        createResource: (resourceType: string) => (resourceType === 'assistant-setting-values' ? {value: 'de'} : {text: 'Added'}),
        deleteResource: () => undefined
    });

    await createAssistantPrompts('11', ['Added']);
    await removeAssistantPrompts('11', ['Hi']);

    // Only the removal needs a lookup (prompts are tracked by text); it reads the row's own relationship, unmapped.
    assert.deepEqual(
        log.filter((call) => call.method === 'getResource').map((call) => [call.resourceType, call.id, (call.options as any).query.include, (call.options as any).validateSchema]),
        [['assistant-versions', '11', 'assistant_user_prompts', false]]
    );
    // …and both writes name the row as their parent.
    assert.deepEqual((log.find((call) => call.method === 'createResource')?.options as any).relationships, {
        assistant_version: {data: {type: 'assistant-versions', id: '11'}}
    });
    assert.deepEqual(log.filter((call) => call.method === 'deleteResource').map((call) => [call.resourceType, call.id]), [['assistant-user-prompts', '1']]);
});

test('client: setting a value updates the existing setting-value row of the draft', async () => {
    // The options store is consulted for the setting's id; it is seeded directly.
    const options = await import('../../../resources/js/plugins/assistants/stores/AssistantOptionsStore.svelte.js');
    options.assistantOptionsStore.settings = [{id: '3', key: 'language', options: []}] as never;
    const log = install({
        getResource: () => ({id: '11', assistant_setting_values: [{id: '2', value: 'en', setting: {id: '3', key: 'language'}}]}),
        updateResource: () => ({})
    });

    await updateAssistantSetting('11', 'language', 'de');

    assert.deepEqual(
        log.filter((call) => call.method === 'updateResource').map((call) => [call.resourceType, call.id, call.attributes]),
        [['assistant-setting-values', '2', {value: 'de'}]]
    );
});

test('client: submission blocks — the list is read with its users, block and unblock post the user id', async () => {
    const log = install({
        getResourceCollection: () => [
            {
                id: '50',
                reason: 'Spam',
                lifted_at: null,
                created_at: '2026-12-06T10:00:00Z',
                user: {id: '5', display_name: 'Ada'},
                blocked_by_user: {id: '9', display_name: 'Admin'}
            },
            {id: '51', reason: 'Old', lifted_at: '2026-12-07T10:00:00Z', user: {id: '6', display_name: 'Bob'}}
        ]
    });

    const blocks = await listSubmissionBlocks();
    await blockUser('7', 'Spam');
    await unblockUser('7');

    assert.equal(log[0]?.resourceType, 'assistant-submission-blocks');
    assert.deepEqual((log[0]?.options as any).query.include, ['user', 'blocked_by_user']);
    assert.deepEqual(blocks.map((block) => [block.userId, block.reason, block.liftedAt, block.blockedBy?.displayName ?? null]), [
        ['5', 'Spam', null, 'Admin'],
        ['6', 'Old', '2026-12-07T10:00:00Z', null]
    ]);
    assert.equal(log[1]?.action, 'actions/block');
    assert.deepEqual(log[1]?.body, {data: {type: 'assistant-submission-blocks', attributes: {userId: 7, reason: 'Spam'}}});
    assert.equal(log[2]?.action, 'actions/unblock');
    assert.deepEqual(log[2]?.body, {data: {type: 'assistant-submission-blocks', attributes: {userId: 7}}});
});

test('client: a rejected write surfaces as the caller\'s error', async () => {
    install({
        updateResource: () => {
            throw new Error('422');
        }
    });

    await assert.rejects(updateAssistantVersion('11', {type: 'assistant-versions', attributes: {}}));
});

test('client: createEmptyAssistant round-trips through the wire schema with no rows', () => {
    const empty = createEmptyAssistant();
    assert.equal(empty.draft, null);
    assert.equal(empty.release, null);
});
