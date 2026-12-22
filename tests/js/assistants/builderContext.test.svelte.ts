import assert from 'node:assert/strict';
import {test} from 'node:test';
import {setHawkiApp} from '../../../resources/js/legacy/legacy.js';
import type {RestApi} from '../../../resources/js/kernel/api/RestApi.js';
import {BuilderContext} from '../../../resources/js/plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js';
import AssistantsSchema from '../../../resources/js/plugins/assistants/api/schemas/resources/assistants.schema.js';
import {ReleaseMode} from '../../../resources/js/plugins/assistants/types/assistant/ReleaseMode.js';
import {ApiError} from '../../../resources/js/plugins/assistants/api/errors.js';

/**
 * Fake RestApi + stores for one builder session. Reads and action responses
 * are validated and mapped through the registered `assistants` schema, as
 * the real one does, so the context sees the domain objects it would see in
 * the app. Handlers answer in *decoded* shape; the JSON:API decoding itself
 * is covered by the client tests.
 */
// eslint-disable-next-line @typescript-eslint/no-explicit-any -- typed loosely on purpose: the fakes only record calls.
const handlers: Record<string, ((...args: any[]) => any) | undefined> = {};
const calls: Array<Record<string, unknown>> = [];
setHawkiApp({
    // The signed-in user (id 5), as the connection resource describes it.
    connection: {isAuthenticated: true, hasUserInfo: true, userinfo: {id: 5}},
    stores: {
        get: (name: string) =>
            name === 'ai-models'
                ? {authorizationState: 'ready', models: [], getOneById: () => undefined}
                : {authorizationState: 'ready'}
    },
    restApi: {
        getResource: async (resourceType: string, id: string, options: any) => {
            calls.push({method: 'getResource', resourceType, id, options});
            return AssistantsSchema.parse(handlers.getResource?.(resourceType, id, options));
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
            calls.push({method: 'postToResourceAction', resourceType, action, body});
            const decoded = handlers.postToResourceAction?.(resourceType, action, body) ?? {};
            // Handlers answer in decoded shape; the caller's schema maps it,
            // as the real `fetch` does after the JSON:API decoder ran.
            return options?.schema ? options.schema.parse(decoded) : decoded;
        },
        fetch: async () => ({data: []})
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

const toasts: string[] = [];
const newBuilder = () => {
    toasts.length = 0;
    return new BuilderContext(
        {error: (m: string) => toasts.push(`error:${m}`), success: (m: string) => toasts.push(`success:${m}`)} as never,
        (key: string) => key
    );
};

/** The identity as the builder opens it: a draft row next to a live release, unlocked. */
function wire(overrides: Record<string, unknown> = {}) {
    return {
        id: '10',
        handle: 'my-assistant',
        draft_locked: false,
        created_at: '2026-12-01T10:00:00Z',
        updated_at: '2026-12-02T10:00:00Z',
        draft: {id: '11', release_state: 'draft', version: 2, release_stage: 'draft', draft_locked: false, name: 'Draft name'},
        release: {id: '12', release_state: 'release', version: 1, release_stage: 'private', draft_locked: false, name: 'Live'},
        pending_release: null,
        reviews: [],
        _links: {
            update: {href: '/api/hawki/v1/assistants/10', meta: {message: 'ALLOWED'}},
            release: {href: '/api/hawki/v1/assistants/10/actions/release', meta: {message: 'ALLOWED'}}
        },
        ...overrides
    };
}

async function opened(overrides: Record<string, unknown> = {}, next: Record<string, any> = {}) {
    const log = install({getResource: () => wire(overrides), ...next});
    const builder = newBuilder();
    await builder.edit('10');
    log.length = 0;
    return {builder, log};
}

/** Lets the debounced autosave fire and finish — without a commit point, so a picked handle stays unsaved. */
async function settle() {
    await new Promise((resolve) => setTimeout(resolve, 1100));
    for (let tick = 0; tick < 5; tick++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

test('session start: the builder edits the draft row, with the live release beside it', async () => {
    const {builder} = await opened();

    assert.equal(builder.draftRowId, '11');
    assert.equal(builder.hasLiveRelease, true);
    assert.equal(builder.hasDecidableChanges, true);
    assert.equal(builder.draftLocked, false);
    // The flat content is the draft's.
    assert.equal(builder.draft.name, 'Draft name');
});

test('session start: a released assistant without a draft gets one before editing', async () => {
    const log = install({
        createResource: () => ({id: '11', release_state: 'draft', version: 0, release_stage: 'draft'}),
        getResource: () => (handlers.createResource ? wire({draft: {id: '11', release_state: 'draft', version: 0, release_stage: 'draft'}}) : wire({draft: null}))
    });
    let created = false;
    handlers.createResource = () => {
        created = true;
        return {id: '11', release_state: 'draft', version: 0, release_stage: 'draft'};
    };
    handlers.getResource = () => (created ? wire({draft: {id: '11', release_state: 'draft', version: 0, release_stage: 'draft'}}) : wire({draft: null}));

    const builder = newBuilder();
    await builder.edit('10');

    const create = log.find((call) => call.method === 'createResource');
    assert.equal(create?.resourceType, 'assistant-versions');
    assert.deepEqual((create?.options as any).relationships, {assistant: {data: {type: 'assistants', id: '10'}}});
    assert.equal(builder.draftRowId, '11');
});

/** The block row the builder's lookup accepts: the signed-in user's (id 5) block, still in force. */
const activeBlock = {id: '50', reason: 'Spam', lifted_at: null, user: {id: '5', display_name: 'Ada'}};

test('session start: the user\'s submission block is read whatever the session was opened for', async (t) => {
    t.after(() => sessionStorage.removeItem('assistant_builder_intent'));
    let blocks: Array<Record<string, unknown>> = [];
    install({
        getResource: () => wire(),
        getResourceCollection: (resourceType: string) => (resourceType === 'assistant-submission-blocks' ? blocks : [])
    });
    const blockReads = () => calls.filter((call) => call.method === 'getResourceCollection' && call.resourceType === 'assistant-submission-blocks').length;

    // Opened through the builder's edit intent — the path the detail page uses, and the one that used to skip the lookup.
    sessionStorage.setItem('assistant_builder_intent', JSON.stringify({type: 'edit', id: '10'}));
    const free = newBuilder();
    calls.length = 0;
    await free.init();
    assert.equal(blockReads(), 1);
    assert.equal(free.releaseStatus, 'released');

    // The same opening under a block in force: read once, and the publish step follows it.
    blocks = [activeBlock];
    sessionStorage.setItem('assistant_builder_intent', JSON.stringify({type: 'edit', id: '10'}));
    const blocked = newBuilder();
    calls.length = 0;
    await blocked.init();
    await drain();
    assert.equal(blockReads(), 1);
    assert.equal(blocked.submissionBlock?.reason, 'Spam');
    assert.equal(blocked.releaseStatus, 'blocked');
});

test('session start: an org admin is not blocked by another user\'s block', async (t) => {
    t.after(() => sessionStorage.removeItem('assistant_builder_intent'));
    // The index is policy-scoped: an org admin sees every active block of their organizations.
    install({
        getResource: () => wire(),
        getResourceCollection: (resourceType: string) => (resourceType === 'assistant-submission-blocks'
            ? [{id: '60', reason: 'Spam', lifted_at: null, user: {id: '6', display_name: 'Bob'}}]
            : [])
    });
    sessionStorage.setItem('assistant_builder_intent', JSON.stringify({type: 'edit', id: '10'}));

    const admin = newBuilder();
    await admin.init();
    await drain();

    assert.equal(admin.submissionBlock, null);
    assert.equal(admin.releaseStatus, 'released');
});

test('autosave: content is PATCHed to the draft row, never to the identity', async () => {
    const {builder, log} = await opened();

    builder.set('name', 'Renamed');
    await settle();

    const writes = log.filter((call) => call.method === 'updateResource');
    assert.equal(writes.length, 1);
    assert.equal(writes[0]?.resourceType, 'assistant-versions');
    assert.equal(writes[0]?.id, '11');
    assert.deepEqual(writes[0]?.attributes, {name: 'Renamed'});
    // … and the change is no longer pending.
    assert.equal(builder.isDirty, false);
});

/** An unreleased identity: its handle is writable and follows the name until edited by hand. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any -- the handlers are recorded loosely, like the RestApi fake they answer.
const drafting = (overrides: Record<string, unknown> = {}, next: Record<string, any> = {}) => opened({release: null, handle: null, ...overrides}, next);

/** Every write that reached the identity, as `[id, attributes]`. */
const identityWrites = (log: Array<Record<string, unknown>>) =>
    log.filter((call) => call.method === 'updateResource' && call.resourceType === 'assistants').map((call) => [call.id, call.attributes]);

/** The server's validation verdict on the handle, as the transport delivers it. */
const refused = (detail: string) =>
    new ApiError('422', 422, [{source: {pointer: '/data/attributes/handle'}, detail}]);

/** Lets fire-and-forget follow-ups (the state refetch after a lock) settle. */
async function drain() {
    for (let tick = 0; tick < 5; tick++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

test('handle: while drafting it rides the autosave — its own request to the identity, repeatable', async () => {
    const {builder, log} = await drafting();

    builder.set('name', 'Fancy Assistant');
    await settle();

    // The derived handle landed on the identity, the content on the draft row.
    assert.deepEqual(log.filter((call) => call.method === 'updateResource').map((call) => [call.resourceType, call.id, call.attributes]), [
        ['assistants', '10', {handle: 'fancy-assistant'}],
        ['assistant-versions', '11', {name: 'Fancy Assistant'}]
    ]);
    assert.equal(builder.handleFrozen, false);
    assert.equal(builder.isDirty, false);
    assert.equal(builder.handleAvailable, true);

    // A rename moves the handle with it: nothing is frozen before a release.
    builder.set('name', 'Other Name');
    await settle();

    assert.deepEqual(identityWrites(log), [
        ['10', {handle: 'fancy-assistant'}],
        ['10', {handle: 'other-name'}]
    ]);
});

test('handle: an emptied field is saved as null, never as an empty string', async () => {
    const {builder, log} = await drafting();

    builder.set('name', 'Named');
    await builder.flushSave();

    // Clearing the name clears the handle it derived.
    builder.set('name', '');
    await builder.flushSave();
    assert.deepEqual(identityWrites(log), [
        ['10', {handle: 'named'}],
        ['10', {handle: null}]
    ]);
    assert.equal(builder.draft.handle, null);

    // So does emptying the field by hand.
    builder.set('handle', 'typed');
    builder.set('handle', '');
    await builder.flushSave();
    assert.equal(builder.draft.handle, null);
    assert.deepEqual(identityWrites(log).at(-1), ['10', {handle: null}]);
    assert.equal(builder.isDirty, false);
});

test('handle: once the identity has a release row the handle is frozen — a rename does not move it', async () => {
    const {builder, log} = await opened();

    builder.set('name', 'A Completely Different Name');
    builder.set('handle', 'something-else');
    await settle();

    assert.equal(builder.handleFrozen, true);
    assert.equal(builder.draft.handle, 'my-assistant');
    assert.equal(identityWrites(log).length, 0);
    // The rename itself is not held back by it.
    assert.deepEqual(log.find((call) => call.method === 'updateResource')?.attributes, {name: 'A Completely Different Name'});
});

test('handle: a taken handle the user typed gets its inline error and stays unsaved', async () => {
    const {builder, log} = await drafting({handle: 'first-handle'});
    install({
        getResource: () => wire({release: null, handle: 'first-handle'}),
        updateResource: (resourceType: string, _id: string, attributes: {handle?: string}) => {
            if (resourceType === 'assistants' && 'taken-handle' === attributes.handle) throw refused('validation.unique');
            return {};
        }
    });

    builder.set('handle', 'taken-handle');
    await builder.flushSave();

    assert.deepEqual(identityWrites(log), [['10', {handle: 'taken-handle'}]]);
    assert.equal(builder.handleFrozen, false);
    assert.equal(builder.validator.errorFor('handle'), 'assistants.builder.general.handle_taken');
    assert.equal(builder.isDirty, true);

    // Not re-sent by the next save until the user edits it.
    await builder.flushSave();
    assert.equal(identityWrites(log).length, 1);

    // … and once they do, the new pick is judged.
    builder.set('handle', 'free-handle');
    await builder.flushSave();
    assert.equal(identityWrites(log).length, 2);
    assert.equal(builder.isDirty, false);
});

test('handle: a taken handle derived from the name is retried with a suffix', async () => {
    const {builder, log} = await drafting();
    install({
        getResource: () => wire({release: null, handle: null}),
        updateResource: (_resourceType: string, _id: string, attributes: {handle?: string}) => {
            if ('popular' === attributes.handle) throw refused('validation.unique');
            return {};
        }
    });

    builder.set('name', 'Popular');
    await builder.flushSave();

    assert.deepEqual(identityWrites(log), [
        ['10', {handle: 'popular'}],
        ['10', {handle: 'popular-2'}]
    ]);
    // The accepted candidate is what the draft shows; nothing is left to fix.
    assert.equal(builder.draft.handle, 'popular-2');
    assert.equal(builder.validator.errorFor('handle'), undefined);
    assert.equal(builder.isDirty, false);
});

test('handle: a lock rejection is the server\'s call — its state is taken over', async () => {
    let locked = false;
    const refuseWhileLocked = (resourceType: string) => {
        if (resourceType !== 'assistants') return {};
        locked = true;
        throw new ApiError('422', 422, [{detail: 'Assistant handle is locked (review_pending) and cannot be changed.'}]);
    };
    await drafting({handle: 'first-handle'}, {updateResource: refuseWhileLocked});
    install({
        getResource: () => (locked ? wire({release: null, handle: 'first-handle', draft_locked: true, lock_reason: 'review_pending'}) : wire({release: null, handle: 'first-handle'})),
        updateResource: refuseWhileLocked
    });
    const builder = newBuilder();
    await builder.edit('10');
    const log = calls;

    builder.set('handle', 'renamed');
    await builder.flushSave();
    await drain();

    assert.deepEqual(identityWrites(log), [['10', {handle: 'renamed'}]]);
    // The pick was not the user's to fix: the server's state wins, the draft is locked.
    assert.equal(builder.draft.handle, 'first-handle');
    assert.equal(builder.draftLocked, true);
    assert.equal(builder.lockReason, 'review_pending');
    assert.equal(toasts.length, 1);
    assert.ok(toasts[0]!.startsWith('error:assistants.builder.toast.save_failed Assistant handle is locked (review_pending)'));
});

test('release: the action lands pending edits first and takes the server\'s state over', async () => {
    const after = wire({
        draft_locked: true,
        lock_reason: 'release_in_preparation',
        pending_release: {id: '13', release_state: 'approved', version: 2, release_stage: 'private'}
    });
    let released = false;
    const {builder, log} = await opened(
        {},
        {
            postToResourceAction: () => {
                released = true;
                return after;
            },
            // The server answers the release with the locked state; a refetch would too.
            getResource: () => (released ? after : wire())
        }
    );

    builder.set('name', 'Final name');
    const ok = await builder.requestRelease(ReleaseMode.PRIVATE, '  note  ');

    assert.equal(ok, true);
    const release = log.find((call) => call.method === 'postToResourceAction');
    assert.equal(release?.resourceType, 'assistants');
    assert.ok(String(release?.action).startsWith('10/actions/release'));
    assert.deepEqual(release?.body, {data: {type: 'assistants', attributes: {release_stage: 'private', note: 'note'}}});
    // The pending edit went out before the release…
    assert.deepEqual(log.filter((call) => call.method === 'updateResource').map((call) => call.id), ['11']);
    assert.ok(log.findIndex((call) => call.method === 'updateResource') < log.findIndex((call) => call.method === 'postToResourceAction'));
    // … and the builder now mirrors the locked, releasing state.
    assert.equal(builder.draftLocked, true);
    assert.equal(builder.lockReason, 'release_in_preparation');
    assert.equal(builder.draft.pendingRelease?.id, '13');
    assert.equal(builder.isCommitted, true);
    assert.deepEqual(toasts.splice(0), ['success:assistants.builder.publish.release_started']);
});

test('release: a failed release reports and leaves the session editable', async () => {
    const {builder} = await opened({}, {
        postToResourceAction: () => {
            throw new Error('403');
        }
    });

    const ok = await builder.requestRelease(ReleaseMode.ORGANIZATIONAL);

    assert.equal(ok, false);
    assert.equal(builder.isCommitted, false);
    assert.equal(builder.draftLocked, false);
    assert.equal(toasts.length, 1);
    assert.ok(toasts.pop()!.startsWith('error:'));
});

test('lock: while the draft is locked nothing is saved and nothing is edited', async () => {
    const {builder, log} = await opened({draft_locked: true, lock_reason: 'review_pending'});

    builder.set('name', 'Ignored');
    await settle();

    assert.equal(log.length, 0);
    assert.equal(builder.draft.name, 'Draft name');
    assert.equal(builder.draftLocked, true);
});

test('exit: declining deletes the draft row; discarding an unreleased assistant deletes the assistant', async () => {
    const released = await opened();
    await released.builder.discardChanges();
    assert.deepEqual(released.log.filter((call) => call.method === 'deleteResource').map((call) => [call.resourceType, call.id]), [['assistant-versions', '11']]);
    assert.equal(released.builder.isDiscarded, true);

    const draftOnly = await opened({release: null});
    await draftOnly.builder.discardDraft();
    assert.deepEqual(draftOnly.log.filter((call) => call.method === 'deleteResource').map((call) => [call.resourceType, call.id]), [['assistants', '10']]);
    assert.equal(draftOnly.builder.hasLiveRelease, false);
    assert.equal(draftOnly.builder.hasDecidableChanges, false);
});
