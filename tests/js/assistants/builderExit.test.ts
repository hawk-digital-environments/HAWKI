import assert from 'node:assert/strict';
import {test} from 'node:test';
import {
    discardOnExit,
    exitCaseOf,
    exitDialogVariant
} from '../../../resources/js/plugins/assistants/modules/builder/contexts/builderExit.js';
import type {BuilderMode} from '../../../resources/js/plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js';

/** A session state the exit decision reads; the happy path of a live edit session by default. */
function session(overrides: Partial<Parameters<typeof exitCaseOf>[0]> = {}) {
    return {
        isDiscarded: false,
        isCommitted: false,
        loading: false,
        mode: 'edit' as BuilderMode,
        ownsDraftRecord: false,
        hasSessionChanges: false,
        hasDecidableChanges: false,
        hasIdentity: true,
        ...overrides
    };
}

test('exit: a draft next to a live release is always the three-way decision, even untouched', () => {
    assert.equal(exitCaseOf(session({hasDecidableChanges: true})), 'decide');
    assert.equal(exitCaseOf(session({hasDecidableChanges: true, hasSessionChanges: true})), 'decide');
    // It outranks "this session minted the record" too.
    assert.equal(exitCaseOf(session({hasDecidableChanges: true, ownsDraftRecord: true})), 'decide');
    assert.equal(exitDialogVariant('decide'), 'decide');
});

test('exit: an assistant without a live version is keep-or-discard when something changed', () => {
    assert.equal(exitCaseOf(session({hasSessionChanges: true})), 'keep-or-discard');
    assert.equal(exitCaseOf(session({hasSessionChanges: true, mode: 'create', ownsDraftRecord: true})), 'keep-or-discard');
    assert.equal(exitDialogVariant('keep-or-discard'), 'draft');
});

test('exit: a record this session minted and nobody touched is deleted without asking', () => {
    assert.equal(exitCaseOf(session({mode: 'create', ownsDraftRecord: true})), 'delete-untouched');
    assert.equal(exitCaseOf(session({mode: 'remix', ownsDraftRecord: true})), 'delete-untouched');
    // An existing assistant that was only looked at is left as it is.
    assert.equal(exitCaseOf(session({mode: 'edit'})), 'none');
    assert.equal(exitDialogVariant('delete-untouched'), null);
    assert.equal(exitDialogVariant('none'), null);
});

test('exit: nothing is asked once the outcome is settled or the session is not up', () => {
    assert.equal(exitCaseOf(session({hasDecidableChanges: true, isDiscarded: true})), 'none');
    // Committed: the release was requested from the Publish tab — the decision was made.
    assert.equal(exitCaseOf(session({hasDecidableChanges: true, isCommitted: true})), 'none');
    assert.equal(exitCaseOf(session({hasSessionChanges: true, isCommitted: true})), 'none');
    assert.equal(exitCaseOf(session({hasDecidableChanges: true, loading: true})), 'none');
    assert.equal(exitCaseOf(session({mode: 'init', ownsDraftRecord: true})), 'none');
    assert.equal(exitCaseOf(session({hasIdentity: false, ownsDraftRecord: true})), 'none');
});

/** A builder double that only records which discard it was asked for. */
function builderFake(decidable: boolean) {
    const calls: string[] = [];
    return {
        calls,
        hasDecidableChanges: decidable,
        discardChanges: async () => {
            calls.push('discardChanges');
        },
        discardDraft: async () => {
            calls.push('discardDraft');
        }
    };
}

test('exit: declining deletes the draft row and leaves the released assistant alone', async () => {
    const builder = builderFake(true);

    await discardOnExit(builder);

    assert.deepEqual(builder.calls, ['discardChanges']);
});

test('exit: discarding an assistant without a live version deletes the assistant', async () => {
    const builder = builderFake(false);

    await discardOnExit(builder);

    assert.deepEqual(builder.calls, ['discardDraft']);
});

test('exit: a failed delete propagates, so the guard keeps the user in the builder', async () => {
    const builder = {
        hasDecidableChanges: true,
        discardChanges: async () => {
            throw new Error('422');
        },
        discardDraft: async () => {
            assert.fail('the whole assistant must not be deleted here');
        }
    };

    await assert.rejects(discardOnExit(builder), /422/);
});
