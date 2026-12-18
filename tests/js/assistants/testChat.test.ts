import assert from 'node:assert/strict';
import {test} from 'node:test';
import {createChatConfig, REQUIRED_FIELD_LABELS} from '../../../resources/js/plugins/assistants/components/testChat/stream/chatConfig.svelte.js';
import {buildStreamRequestBody, createChatStore} from '../../../resources/js/plugins/assistants/components/testChat/stream/chatStore.svelte.js';
import type {ChatConfigApi} from '../../../resources/js/plugins/assistants/components/testChat/stream/chatConfig.svelte.js';
import type {Assistant} from '../../../resources/js/plugins/assistants/types/assistant/Assistant.js';

/** Minimal draft factory: only the fields the config/payload consume. */
function draft(overrides: Record<string, unknown> = {}): Assistant {
    return {
        name: 'Test',
        handle: 'test-assistant',
        model: 'gpt-test',
        systemPrompt: '',
        aiTools: [],
        temp: 0.7,
        topP: 0.95,
        ...overrides,
    } as unknown as Assistant;
}

test('missingRequired: system prompt and tools both empty lists what is missing', () => {
    // Unsaved draft: system prompt AND handle missing.
    const config = createChatConfig(() => draft({handle: null}));
    assert.deepEqual(config.missingRequired, ['systemPrompt', 'handle']);
});

test('missingRequired: a saved assistant only lacks the system prompt', () => {
    const config = createChatConfig(() => draft());
    assert.deepEqual(config.missingRequired, ['systemPrompt']);
});

test('missingRequired: a system prompt or any tool satisfies the trigger', () => {
    assert.deepEqual(
        createChatConfig(() => draft({systemPrompt: 'You are helpful.'})).missingRequired,
        []
    );
    assert.deepEqual(
        createChatConfig(() => draft({aiTools: [{name: 'hawki-rag-full-emb-hawk'}]})).missingRequired,
        []
    );
});

test('missingRequired: never shown for the guide variant', () => {
    const config = createChatConfig(() => draft({handle: null}), 'guide');
    assert.deepEqual(config.missingRequired, []);
});

test('openField rides along for the chips, absent by default', () => {
    const openField = () => {};
    assert.equal(createChatConfig(() => draft(), 'test', {openField}).openField, openField);
    assert.equal(createChatConfig(() => draft()).openField, undefined);
});

test('required chips reuse the builder field labels', () => {
    assert.equal(REQUIRED_FIELD_LABELS.systemPrompt, 'assistants.builder.behaviour.input_system_prompt');
    assert.equal(REQUIRED_FIELD_LABELS.handle, 'assistants.builder.general.input_handle');
});

test('payload: saved assistants stream through the assistant route without raw tools', () => {
    const body = buildStreamRequestBody(draft(), [], 'test');
    const payload = body.payload as Record<string, any>;

    assert.deepEqual(payload.hawkiExtensions, {assistant_handle: 'test-assistant'});
    assert.equal(payload.tools, undefined, 'tools come from server-side composition');
    assert.equal(payload.model, 'gpt-test');
});

test('payload: never-saved drafts keep the raw-fields contract', () => {
    const body = buildStreamRequestBody(
        draft({handle: null, aiTools: [{name: 'hawki-rag-full-emb-hawk'}]}),
        [],
        'test',
    );
    const payload = body.payload as Record<string, any>;

    assert.equal(payload.hawkiExtensions, undefined);
    assert.deepEqual(payload.tools, ['hawki-rag-full-emb-hawk']);
});

test('payload: an empty handle string is treated as unsaved', () => {
    const body = buildStreamRequestBody(draft({handle: ''}), [], 'test');
    const payload = body.payload as Record<string, any>;
    assert.equal(payload.hawkiExtensions, undefined);
    assert.deepEqual(payload.tools, []);
});

test('payload: the builder addresses its draft row, whatever the handle says', () => {
    // The builder always carries the row it edits; the draft is what the creator tests.
    const body = buildStreamRequestBody(draft({draft: {id: '11'}}), [], 'test');
    const payload = body.payload as Record<string, any>;

    assert.deepEqual(payload.hawkiExtensions, {assistant_version: '11'});
    assert.equal(payload.tools, undefined, 'tools come from server-side composition off the row');
    assert.equal(payload.model, 'gpt-test');
});

test('payload: the detail page shows the released assistant, so it addresses the live release by handle', () => {
    // No draft row on a public fetch — the handle is the only address there is.
    const body = buildStreamRequestBody(draft({draft: null, release: {id: '12'}}), [], 'test');
    assert.deepEqual((body.payload as Record<string, any>).hawkiExtensions, {assistant_handle: 'test-assistant'});
});

test('payload: the guide variant never addresses the assistant', () => {
    const body = buildStreamRequestBody(draft({draft: {id: '11'}}), [], 'guide');
    const payload = body.payload as Record<string, any>;

    assert.equal(payload.hawkiExtensions, undefined);
    assert.deepEqual(payload.tools, []);
});

test('send: pending edits are flushed before the request goes out', async () => {
    const order: string[] = [];
    const originalFetch = globalThis.fetch;
    const originalDocument = globalThis.document;
    // eslint-disable-next-line @typescript-eslint/no-explicit-any -- a stub transport: it records when it was called and answers a finished stream.
    (globalThis as any).fetch = async (url: string, init: RequestInit) => {
        order.push('fetch');
        const body = JSON.parse(String(init.body)) as {payload: {hawkiExtensions?: unknown}};
        order.push(JSON.stringify(body.payload.hawkiExtensions));
        return new Response(
            new ReadableStream<Uint8Array>({
                start(controller) {
                    controller.enqueue(new TextEncoder().encode(JSON.stringify({type: 'completion', content: null, isDone: true}) + '\n'));
                    controller.close();
                }
            }),
            {status: 200}
        );
    };
    // The CSRF lookup reads a meta tag; there is none outside a browser.
    // eslint-disable-next-line @typescript-eslint/no-explicit-any -- same stub scope as `fetch`.
    (globalThis as any).document = {querySelector: () => null};

    try {
        const config: ChatConfigApi = {
            get assistant(): Assistant {
                return draft({draft: {id: '11'}});
            },
            hasModel: true,
            variant: 'test',
            missingRequired: [],
            openField: undefined,
            beforeSend: async () => {
                order.push('flush');
            }
        };
        const chat = createChatStore(config);

        await chat.send('Hello');

        assert.deepEqual(order, ['flush', 'fetch', JSON.stringify({assistant_version: '11'})]);
        assert.equal(chat.status, 'idle');
        assert.equal(chat.messages.length, 2);
    } finally {
        globalThis.fetch = originalFetch;
        (globalThis as any).document = originalDocument;
    }
});
