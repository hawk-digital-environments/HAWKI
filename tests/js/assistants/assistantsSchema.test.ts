import assert from 'node:assert/strict';
import {test} from 'node:test';
import AssistantsSchema, {
    assistantIdentityToApi,
    assistantToApi,
    createEmptyAssistant
} from '../../../resources/js/plugins/assistants/api/schemas/resources/assistants.schema.js';
import {
    AssistantVersionResourceSchema,
    toAssistantVersion
} from '../../../resources/js/plugins/assistants/api/schemas/resources/assistant-versions.schema.js';
import {ReleaseMode} from '../../../resources/js/plugins/assistants/types/assistant/ReleaseMode.js';
import {ReviewStage} from '../../../resources/js/plugins/assistants/types/assistant/ReviewStage.js';

/** One content row on the wire, with the content the transform flattens. */
function row(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        id: '11',
        release_state: 'draft',
        version: 1,
        release_stage: 'draft',
        release_note: null,
        published_at: null,
        draft_locked: false,
        name: 'Edited',
        system_prompt: 'draft prompt',
        greeting: 'Hey',
        description: 'draft description',
        detail_description: 'draft details',
        allow_remix: true,
        allow_model_select: false,
        model: 'gpt-test',
        max_tokens: 100,
        temp: 0.5,
        top_p: 0.9,
        assistant_user_prompts: [{id: '1', text: 'Hi'}],
        assistant_setting_values: [{id: '2', value: 'de', setting: {id: '3', key: 'language'}}],
        assistant_avatar: {id: '4', name: '🎓', icon_css: 'background: red'},
        assistant_tags: [{id: '5', text: 'tag'}],
        assistant_category: {id: '6', text: 'category'},
        ...overrides
    };
}

function identity(overrides: Record<string, unknown> = {}): Record<string, unknown> {
    return {
        id: '10',
        handle: 'my-assistant',
        created_at: '2026-12-01T10:00:00Z',
        updated_at: '2026-12-02T10:00:00Z',
        ...overrides
    };
}

const releaseRow = () =>
    row({
        id: '12',
        release_state: 'release',
        version: 3,
        release_stage: 'organizational',
        published_at: '2026-12-03T10:00:00Z',
        name: 'Live',
        system_prompt: 'live prompt',
        warning: 'Known problem',
        assistant_user_prompts: [{id: '7', text: 'Live prompt'}]
    });

test('wire → domain: with the draft included, the flat content is the draft row\'s', () => {
    const assistant = AssistantsSchema.parse(identity({draft: row(), release: releaseRow()}));

    assert.equal(assistant.name, 'Edited');
    assert.equal(assistant.systemPrompt, 'draft prompt');
    assert.deepEqual(assistant.starterPrompts, ['Hi']);
    assert.equal(assistant.language, 'de');
    assert.equal(assistant.formality, null);
    assert.equal(assistant.category?.id, '6');
    assert.equal(assistant.avatar.id, '4');
    // … while the rows themselves stay addressable.
    assert.equal(assistant.draft?.id, '11');
    assert.equal(assistant.release?.id, '12');
    assert.equal(assistant.release?.releaseStage, ReleaseMode.ORGANIZATIONAL);
    assert.equal(assistant.releaseStage, ReleaseMode.ORGANIZATIONAL);
    // The author's warning belongs to the live release, never to the draft.
    assert.equal(assistant.warning, 'Known problem');
});

test('wire → domain: without the draft, the flat content is the live release (the store and the detail page)', () => {
    const assistant = AssistantsSchema.parse(identity({release: releaseRow()}));

    assert.equal(assistant.name, 'Live');
    assert.equal(assistant.systemPrompt, 'live prompt');
    assert.deepEqual(assistant.starterPrompts, ['Live prompt']);
    assert.equal(assistant.draft, null);
    assert.equal(assistant.pendingRelease, null);
});

test('wire → domain: an unreleased assistant reads as draft and has no live stage', () => {
    const assistant = AssistantsSchema.parse(identity({draft: row()}));

    assert.equal(assistant.release, null);
    assert.equal(assistant.releaseStage, ReleaseMode.DRAFT);
    assert.equal(assistant.warning, null);
});

test('wire → domain: the category falls back to the identity for a row included without that segment', () => {
    const live = releaseRow();
    delete live.assistant_category;

    const viaIdentity = AssistantsSchema.parse(identity({release: live, assistant_category: {id: '9', text: 'live category'}}));
    assert.equal(viaIdentity.category?.id, '9');

    // The draft's own category wins over the identity's read-only view.
    const viaDraft = AssistantsSchema.parse(identity({draft: row(), assistant_category: {id: '9', text: 'live category'}}));
    assert.equal(viaDraft.category?.id, '6');
});

test('wire → domain: the draft lock and its reason come from the identity', () => {
    const locked = AssistantsSchema.parse(identity({draft: row(), draft_locked: true, lock_reason: 'release_in_preparation'}));
    assert.equal(locked.draftLocked, true);
    assert.equal(locked.lockReason, 'release_in_preparation');

    // A lock without a reason is a pending review.
    assert.equal(AssistantsSchema.parse(identity({draft_locked: true})).lockReason, 'review_pending');
    // The reason is only read while locked.
    const unlocked = AssistantsSchema.parse(identity({lock_reason: 'review_pending'}));
    assert.equal(unlocked.draftLocked, false);
    assert.equal(unlocked.lockReason, null);
});

test('wire → domain: the review history is newest first and `review` is its newest row', () => {
    const assistant = AssistantsSchema.parse(
        identity({
            reviews: [
                {id: '1', status: 'denied', message: 'Too vague', reviewed_at: '2026-11-01T10:00:00Z', created_at: '2026-10-01T10:00:00Z'},
                {id: '5', status: 'open', requested_release_stage: 'federated', submitted_at: '2026-12-05T10:00:00Z'}
            ]
        })
    );

    assert.deepEqual(assistant.reviews.map((review) => review.id), ['5', '1']);
    assert.equal(assistant.review?.status, ReviewStage.OPEN);
    assert.equal(assistant.review?.requestedReleaseStage, ReleaseMode.FEDERATED);
    assert.equal(assistant.review?.submittedAt, '2026-12-05T10:00:00Z');
    assert.equal(assistant.reviews[1]?.message, 'Too vague');
    // A row decides when it was submitted if it carries no explicit date.
    assert.equal(assistant.reviews[1]?.submittedAt, '2026-10-01T10:00:00Z');
    // An identity that was never submitted has no reviews at all.
    assert.equal(AssistantsSchema.parse(identity({})).review, null);
});

test('row descriptor: a prepared release reports files that failed to index', () => {
    const ok = AssistantsSchema.parse(identity({pending_release: row({id: '13', release_state: 'approved'})}));
    assert.equal(ok.pendingRelease?.releaseState, 'approved');
    assert.equal(ok.pendingRelease?.filesFailed, false);

    const failed = AssistantsSchema.parse(
        identity({pending_release: row({id: '13', release_state: 'approved', assistant_attachments: [{id: '20', rag_status: 'ingested'}, {id: '21', rag_status: 'failed'}]})})
    );
    assert.equal(failed.pendingRelease?.filesFailed, true);
});

test('row descriptor: the standalone resource fills what a row always has', () => {
    const parsed = toAssistantVersion(AssistantVersionResourceSchema.parse({id: '30'}));
    assert.deepEqual(parsed, {
        id: '30',
        releaseState: 'draft',
        version: 0,
        releaseStage: ReleaseMode.DRAFT,
        releaseNote: null,
        warning: null,
        publishedAt: null,
        draftLocked: false,
        filesFailed: false
    });
});

test('write: the content PATCH addresses the draft row and carries only content', () => {
    const assistant = {
        ...createEmptyAssistant(),
        id: '10',
        draft: {...createEmptyAssistant().draft!, id: '11'},
        name: 'Name',
        systemPrompt: 'Prompt',
        handle: 'taken-handle'
    };

    const body = assistantToApi(assistant, new Set(['name', 'systemPrompt', 'handle', 'releaseStage', 'draftLocked']));

    assert.equal(body.type, 'assistant-versions');
    assert.equal(body.id, '11');
    // Only content keys travel: the handle is the identity's, the rest is read-only.
    assert.deepEqual(body.attributes, {name: 'Name', system_prompt: 'Prompt'});
    assert.deepEqual(body.relationships, {});
});

test('write: relationships ride the content PATCH as resource identifiers', () => {
    const assistant = {
        ...createEmptyAssistant(),
        draft: {...createEmptyAssistant().draft!, id: '11'},
        category: {id: '6', text: 'category'},
        tags: [{id: '5', text: 'tag'}]
    };

    const body = assistantToApi(assistant, new Set(['category', 'tags']));
    assert.deepEqual(body.relationships, {
        assistant_category: {data: {type: 'assistant-categories', id: '6'}},
        assistant_tags: {data: [{type: 'assistant-tags', id: '5'}]}
    });

    // Without a category the relationship is cleared explicitly.
    const cleared = assistantToApi({...assistant, category: null}, new Set(['category']));
    assert.deepEqual(cleared.relationships, {assistant_category: {data: null}});
});

test('write: the identity PATCH is the handle and nothing else', () => {
    const assistant = {...createEmptyAssistant(), id: '10', handle: 'fresh-handle', releaseStage: ReleaseMode.PRIVATE};

    assert.deepEqual(assistantIdentityToApi(assistant), {
        type: 'assistants',
        id: '10',
        attributes: {handle: 'fresh-handle'}
    });
    // Driven by changed keys, it stays empty for a save that did not touch the handle.
    assert.deepEqual(assistantIdentityToApi(assistant, new Set(['name'])).attributes, {});
});

test('createEmptyAssistant is a valid, blank domain assistant with no rows', () => {
    const empty = createEmptyAssistant();
    // Anything the builder can set must survive the schema's own shape check.
    const {id, ...shape} = empty;

    assert.equal(id, null);
    assert.equal(empty.draft, null);
    assert.equal(empty.release, null);
    assert.deepEqual(empty.reviews, []);
    assert.equal(empty.draftLocked, false);
    assert.equal('submissionNote' in shape, false);
});
