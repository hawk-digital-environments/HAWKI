import assert from 'node:assert/strict';
import {test} from 'node:test';
import {publishStateOf} from '../../../resources/js/plugins/assistants/modules/builder/contexts/builderReleaseState.js';
import {ReleaseMode} from '../../../resources/js/plugins/assistants/types/assistant/ReleaseMode.js';
import {ReleaseState} from '../../../resources/js/plugins/assistants/types/assistant/ReleaseState.js';
import {ReviewStage} from '../../../resources/js/plugins/assistants/types/assistant/ReviewStage.js';
import type {AssistantVersion} from '../../../resources/js/plugins/assistants/types/assistant/Version.js';
import type {Review} from '../../../resources/js/plugins/assistants/types/assistant/Review.js';

const row = (id: string, releaseStage: ReleaseMode): AssistantVersion => ({
    id,
    releaseState: releaseStage === ReleaseMode.DRAFT ? ReleaseState.DRAFT : ReleaseState.RELEASE,
    version: 1,
    releaseStage,
    releaseNote: null,
    warning: null,
    publishedAt: null,
    draftLocked: false,
    filesFailed: false
});

const review = (status: ReviewStage): Review => ({
    id: '1',
    status,
    message: null,
    requestedReleaseStage: null,
    submittedAt: null,
    reviewedAt: null,
    versionId: null
});

const base = {draftLocked: false, pendingRelease: null, release: null, review: null};

test('publish state: a never-released, never-submitted assistant is a draft', () => {
    assert.equal(publishStateOf(base), 'draft');
});

test('publish state: a prepared release outranks everything, a pending review comes next', () => {
    assert.equal(publishStateOf({...base, pendingRelease: row('2', ReleaseMode.PRIVATE), draftLocked: true}), 'in_preparation');
    assert.equal(publishStateOf({...base, draftLocked: true}), 'under_review');
    // The lock alone is what counts while a review pends, whatever older verdicts say.
    assert.equal(publishStateOf({...base, draftLocked: true, review: review(ReviewStage.DENIED)}), 'under_review');
});

test('publish state: the newest verdict outranks what is live', () => {
    const live = row('3', ReleaseMode.PRIVATE);

    assert.equal(publishStateOf({...base, release: live, review: review(ReviewStage.DENIED)}), 'denied');
    assert.equal(publishStateOf({...base, release: live, review: review(ReviewStage.CANCELED)}), 'canceled');
    // An approved or withdrawn round with nothing pending reads as released.
    assert.equal(publishStateOf({...base, release: live, review: review(ReviewStage.APPROVED)}), 'released');
});

test('publish state: a live release without anything pending is released', () => {
    assert.equal(publishStateOf({...base, release: row('3', ReleaseMode.ORGANIZATIONAL)}), 'released');
});

test('abort: only the author\'s private release in preparation can be stopped from the builder', async () => {
    const {canAbortRelease} = await import('../../../resources/js/plugins/assistants/modules/builder/contexts/builderReleaseState.js');

    assert.equal(canAbortRelease({pendingRelease: row('2', ReleaseMode.PRIVATE)}), true);
    // A public release is the reviewers' to control — the page shows its state without a button.
    assert.equal(canAbortRelease({pendingRelease: row('2', ReleaseMode.ORGANIZATIONAL)}), false);
    assert.equal(canAbortRelease({pendingRelease: row('2', ReleaseMode.FEDERATED)}), false);
    assert.equal(canAbortRelease({pendingRelease: null}), false);
});

test('private target: offered without a release and above a private one, never above a public one', async () => {
    const {canTargetPrivate} = await import('../../../resources/js/plugins/assistants/modules/builder/contexts/builderReleaseState.js');

    assert.equal(canTargetPrivate({release: null}), true);
    assert.equal(canTargetPrivate({release: row('3', ReleaseMode.PRIVATE)}), true);
    // A private version would take a public assistant out of the store — only unpublish demotes.
    assert.equal(canTargetPrivate({release: row('3', ReleaseMode.ORGANIZATIONAL)}), false);
    assert.equal(canTargetPrivate({release: row('3', ReleaseMode.FEDERATED)}), false);
});

test('withdraw: a submission can be withdrawn only while no reviewer has picked it up', async () => {
    const {canCancelSubmission} = await import('../../../resources/js/plugins/assistants/modules/builder/contexts/builderReleaseState.js');

    assert.equal(canCancelSubmission({draftLocked: true, review: review(ReviewStage.OPEN)}), true);
    assert.equal(canCancelSubmission({draftLocked: true, review: review(ReviewStage.IN_PROGRESS)}), false);
    assert.equal(canCancelSubmission({draftLocked: false, review: review(ReviewStage.OPEN)}), false);
    assert.equal(canCancelSubmission({draftLocked: true, review: null}), false);
});
