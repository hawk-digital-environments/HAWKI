import assert from 'node:assert/strict';
import {test, mock} from 'node:test';
import {setHawkiApp} from '../../../resources/js/legacy/legacy.js';
import type {RestApi} from '../../../resources/js/kernel/api/RestApi.js';
import {assistantHandlesStore} from '../../../resources/js/plugins/assistants/stores/AssistantHandlesStore.svelte.js';
import {createEmptyAssistant} from '../../../resources/js/plugins/assistants/api/schemas/resources/assistants.schema.js';
import {ReleaseMode} from '../../../resources/js/plugins/assistants/types/assistant/ReleaseMode.js';
import type {Assistant} from '../../../resources/js/plugins/assistants/types/assistant/Assistant.js';

/**
 * The composer's @-menu reads this store from a `$derived`, and the store
 * loads lazily on that read. A failed load must therefore not leave the
 * store in a state where the very next read loads — and fails — again: a
 * permanent error used to turn into an endless run of requests.
 */

// eslint-disable-next-line @typescript-eslint/no-explicit-any -- the fake records calls and answers from a swappable handler.
let answer: (options: any) => Promise<unknown> = async () => [];
const calls: Array<{filter: string | undefined; include: string[]}> = [];

setHawkiApp({
    restApi: {
        getResourceCollection: async (resourceType: string, options: any) => {
            assert.equal(resourceType, 'assistants');
            calls.push({filter: options.query.filter?.release_stage, include: options.query.include});
            return answer(options);
        }
    } as unknown as RestApi
} as never);

/** Lets queued microtasks and the load they trigger settle. */
async function settle() {
    for (let tick = 0; tick < 6; tick++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

const translate = (key: string) => key;

function released(handle: string, overrides: Partial<Assistant> = {}): Assistant {
    return {
        ...createEmptyAssistant(),
        id: handle,
        handle,
        name: handle,
        releaseStage: ReleaseMode.PRIVATE,
        ...overrides
    };
}

const page = (assistants: Assistant[]) => Object.assign(assistants, {_pagination: {hasNextPage: false}});

test('a failed load is retried only on a read after a pause — never by the reads that follow it', async (t) => {
    mock.timers.enable({apis: ['Date']});
    t.after(() => mock.timers.reset());

    answer = async () => {
        throw new Error('400 allowed_include_paths');
    };
    calls.length = 0;

    for (let read = 0; read < 5; read++) {
        assistantHandlesStore.menuAssistants(translate);
    }
    await settle();

    assert.equal(calls.length, 1);
    assert.match(String(assistantHandlesStore.error), /400/);

    // More reads, more recomputes of the derived that calls them: still the one request.
    for (let read = 0; read < 20; read++) {
        assistantHandlesStore.menuAssistants(translate);
    }
    await settle();
    assert.equal(calls.length, 1);
    assert.deepEqual(assistantHandlesStore.menuAssistants(translate), []);

    // Nothing loads in the background; the next read after the pause does.
    answer = async () => page([released('live-one')]);
    mock.timers.tick(29_999);
    assistantHandlesStore.menuAssistants(translate);
    await settle();
    assert.equal(calls.length, 1);

    mock.timers.tick(1);
    assistantHandlesStore.menuAssistants(translate);
    await settle();
    assert.equal(calls.length, 2);
    assert.deepEqual(assistantHandlesStore.menuAssistants(translate).map((row) => row.chatBinding), ['live-one']);
});

test('a fresh load after invalidate reads the released assistants', async () => {
    answer = async () => page([released('live-one'), released('unreleased', {releaseStage: ReleaseMode.DRAFT})]);
    calls.length = 0;

    // Whatever was scheduled before is dropped; a read loads afresh.
    assistantHandlesStore.invalidate();
    for (let read = 0; read < 4; read++) {
        assistantHandlesStore.menuAssistants(translate);
    }
    await settle();

    assert.equal(calls.length, 1);
    // Only released assistants with a handle are addressable.
    assert.deepEqual(
        assistantHandlesStore.menuAssistants(translate).map((row) => [row.handle, row.chatBinding]),
        [['@live-one', 'live-one']]
    );
    // The starter prompts the chat welcome hero shows come from the live release row.
    assert.ok(calls[0]!.include.includes('release.assistant_user_prompts'));
    assert.equal(calls[0]!.filter, 'private,organizational,federated');
});
