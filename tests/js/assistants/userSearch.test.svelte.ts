import assert from 'node:assert/strict';
import {test, mock} from 'node:test';
import {setHawkiApp} from '../../../resources/js/legacy/legacy.js';
import type {RestApi} from '../../../resources/js/kernel/api/RestApi.js';
import {UserSearch} from '../../../resources/js/plugins/assistants/stores/UserSearch.svelte.js';

/**
 * The share dialog and the submission-blocks page share this lookup; both
 * show whatever it reports, so a stale or post-reset answer must never land.
 */

// eslint-disable-next-line @typescript-eslint/no-explicit-any -- the fake records the query and answers from a swappable handler.
let answer: (query: string) => Promise<unknown> = async () => [];
const asked: string[] = [];

setHawkiApp({
    restApi: {
        getResourceCollection: async (resourceType: string, options: any) => {
            assert.equal(resourceType, 'users');
            asked.push(options.query.filter.search);
            return answer(options.query.filter.search);
        }
    } as unknown as RestApi
} as never);

/** Lets queued microtasks and the lookups they settle land. */
async function settle(): Promise<void> {
    for (let tick = 0; tick < 6; tick++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

function user(id: number, username: string): Record<string, unknown> {
    return {id: String(id), display_name: username.toUpperCase(), username, avatar: null};
}

function withDebounceTimers(t: {after: (fn: () => void) => void}): void {
    mock.timers.enable({apis: ['setTimeout']});
    t.after(() => mock.timers.reset());
    asked.length = 0;
}

test('a text below the minimum asks nothing and leaves the results empty', async (t) => {
    withDebounceTimers(t);

    const search = new UserSearch();
    search.type('ab');
    mock.timers.tick(250);
    await settle();

    assert.deepEqual(asked, []);
    assert.equal(search.query, 'ab');
    assert.deepEqual(search.results, []);
    assert.equal(search.searching, false);
    assert.equal(search.failed, false);
});

test('the lookup runs once the typing pauses and reports what came back', async (t) => {
    withDebounceTimers(t);
    answer = async () => [user(7, 'alice'), user(8, 'bob')];
    const seen: number[][] = [];
    const search = new UserSearch((found) => seen.push(found.map((person) => person.userId)));

    search.type('ali');
    search.type('alice');
    mock.timers.tick(250);
    assert.equal(search.searching, true);
    await settle();

    assert.deepEqual(asked, ['alice']);
    assert.equal(search.query, 'alice');
    assert.deepEqual(search.results.map((person) => [person.userId, person.displayName]), [[7, 'ALICE'], [8, 'BOB']]);
    assert.deepEqual(seen, [[7, 8]]);
    assert.equal(search.searching, false);
});

test('a failed lookup empties the results and flags it', async (t) => {
    withDebounceTimers(t);
    const quiet = console.error;
    console.error = () => {};
    t.after(() => {
        console.error = quiet;
    });
    answer = async () => {
        throw new Error('503');
    };

    const search = new UserSearch();
    search.type('alice');
    mock.timers.tick(250);
    await settle();

    assert.equal(search.failed, true);
    assert.deepEqual(search.results, []);
    assert.equal(search.searching, false);
});

test('a slow earlier answer never overwrites a newer one', async (t) => {
    withDebounceTimers(t);
    let releaseFirst = (): void => {};
    answer = (query) => query === 'first'
        ? new Promise((resolve) => {
            releaseFirst = () => resolve([user(1, 'first-user')]);
        })
        : Promise.resolve([user(2, 'second-user')]);

    const search = new UserSearch();
    search.type('first');
    mock.timers.tick(250);
    await settle();
    search.type('second');
    mock.timers.tick(250);
    await settle();

    assert.deepEqual(search.results.map((person) => person.userId), [2]);

    releaseFirst();
    await settle();

    assert.deepEqual(search.results.map((person) => person.userId), [2], 'the late answer is dropped');
    assert.equal(search.searching, false);
});

test('reset drops a queued lookup and whatever is still in flight', async (t) => {
    withDebounceTimers(t);
    let release = (): void => {};
    answer = () => new Promise((resolve) => {
        release = () => resolve([user(3, 'late')]);
    });

    const search = new UserSearch();

    search.type('queued');
    search.reset();
    mock.timers.tick(250);
    await settle();

    assert.deepEqual(asked, [], 'the queued lookup never ran');

    search.type('in flight');
    mock.timers.tick(250);
    await settle();

    assert.deepEqual(asked, ['in flight']);
    assert.equal(search.searching, true);

    search.reset();
    assert.equal(search.query, '');
    assert.equal(search.searching, false);

    release();
    await settle();

    assert.deepEqual(search.results, [], 'the in-flight answer is dropped');
    assert.equal(search.searching, false);
});
