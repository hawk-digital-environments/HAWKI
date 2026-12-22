import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';

/**
 * While the draft is locked the builder makes the page body `inert`. The two
 * actions an author may still take — withdrawing an open submission, stopping
 * a private release in preparation — must therefore be rendered outside that
 * body (the layout's lock banner). Inside it they are dead buttons.
 */

const BUILDER = fileURLToPath(new URL('../../../resources/js/plugins/assistants/modules/builder/', import.meta.url));
const layout = readFileSync(join(BUILDER, 'pages/advanced/layout.svelte'), 'utf8');
const lockActions = readFileSync(join(BUILDER, 'components/BuilderLockActions.svelte'), 'utf8');
const pages = readFileSync(join(BUILDER, 'pages/advanced/sections/publish.svelte'), 'utf8');

const AUTHOR_LOCK_ACTIONS = /builder\.(cancelSubmission|abortRelease)\(/;

test('the author actions that stay allowed while locked live in the lock banner', () => {
    assert.match(lockActions, AUTHOR_LOCK_ACTIONS);
    const banner = layout.indexOf('<BuilderLockActions');
    const inertBody = layout.indexOf('inert={builder.draftLocked');
    assert.ok(banner !== -1 && inertBody !== -1, 'the layout renders both the lock actions and the inert page body');
    assert.ok(banner < inertBody, 'the lock actions are rendered before (outside) the inert page body');
});

test('no page rendered inside the inert body wires an author lock action', () => {
    // The publish page shows the lock states; its actions moved to the banner.
    assert.doesNotMatch(pages, AUTHOR_LOCK_ACTIONS);
});

test('a public release in preparation still says that the reviewers control it', () => {
    // No abort for the author there — the state and its hint are all the page shows (design 04-07).
    assert.match(pages, /assistants\.builder\.publish\.pipeline_public_hint/);
});
