import { strict as assert } from 'node:assert';
import { test } from 'node:test';
import {
    ChatTransport,
    MESSAGE_HISTORY_CAP
} from '../../../resources/js/plugins/core/modules/chat/transport/ChatTransport.js';
import { OldUiBridgeTransport } from '../../../resources/js/plugins/core/modules/chat/components/composer/contexts/sending/transport/OldUiBridgeTransport.js';
import {
    createToolOrCapabilityWithStateFromTransferString as resolve,
    validatedToolSnapshot
} from '../../../resources/js/plugins/core/modules/chat/components/composer/contexts/slices/toolSliceData.js';
import {
    catalog,
    fallbackModel,
    foreignToolModel,
    model,
    modelStoreFor,
    noToolCallingModel,
    translator
} from './fixtures.js';

/** Transport harness: no hook handlers are registered, so `hooks.apply` hands
 *  every initial value straight back — the plain, user-configured run. */
function fixture(requested = ['capability:web_search:search:{"limit":3}']) {
    const tools = catalog();
    const errors: string[] = [];
    const streams: any[] = [];
    const writes: any[] = [];
    const messages: any[] = [];
    let generations = 0;
    let refreshes = 0;
    let response: Promise<void> | undefined;
    let packet: any = { type: 'message', content: 'Answer' };
    const models = modelStoreFor([model, noToolCallingModel, foreignToolModel, fallbackModel], fallbackModel);
    const app: any = {
        connection: { isAuthenticated: true, userinfo: { id: 1, username: 'alice', name: 'Alice' } },
        translator,
        uriBuilder: { storageFileUri: () => '' },
        hooks: { apply: (_name: string, value: any) => value },
        refreshConnection: async () => {
            refreshes++;
        },
        stores: {
            get: (name: string) =>
                name === 'ai-tools' ? tools
                : name === 'ai-models' ? models
                : { getPromptByType: () => ({ prompt: 'System' }) }
        },
        aiApi: {
            text: async () => 'Title',
            stream: async function* (request: any) {
                streams.push(request);
                yield packet;
            }
        }
    };
    const store: any = {
        active: { slug: 'chat-1', system_prompt: 'System' },
        create: async () => ({ slug: 'chat-1' }),
        upload: async () => 'attachment-1',
        encryptText: async (value: string) => value,
        persistMessage: async (_slug: string, value: any) => {
            writes.push(value);
            return {
                message_id: value.message_id ?? String(writes.length),
                message_role: value.isAi ? 'assistant' : 'user',
                content: { text: value.__plainText },
                metadata: value.metadata,
                model: value.model
            };
        },
        beginGeneration: () => {
            generations++;
        },
        finishGeneration: () => {
            generations--;
        },
        appendMessage: (_slug: string, value: any) => messages.push(value),
        // No backing API for the conversation↔assistant binding here; no send addresses an assistant.
        updateAssistantHandle: async () => {},
        patchMessage: () => {},
        removeCachedMessage: () => {},
        replaceMessage: () => {},
        messagesFor: () => messages,
        findMessage: () => null,
        conversationName: () => 'Title',
        rename: async () => {}
    };
    const context: any = {
        message: 'Keep this draft',
        mode: { isEdit: false, isThread: false },
        model: { current: model },
        modelParameters: { requestParameters: { temperature: 0.4 }, get: () => 0.4 },
        systemPrompt: 'System',
        attachments: { list: [] },
        tools: {
            active: requested.map((value) => resolve(value, tools)),
            reconcile: () => false,
            validatedActive: () => validatedToolSnapshot(requested, tools, model).map((value) => resolve(value, tools))
        }
    };
    const options: any = {
        context,
        status: {
            failed: false,
            accepted: false,
            markAccepted() {
                this.accepted = true;
            },
            hasFileUuid: () => false,
            getFileUuid: () => 'attachment-1',
            setFileProgress: () => {},
            setFileUuid: () => {},
            addFileIssue: () => {}
        },
        setResponse: () => {},
        setResponseFailed: (error: string) => errors.push(error),
        waitForResponse: (handler: any) => {
            response = handler({
                setAbortController: () => {},
                triggerBodyChunk: () => {},
                triggerReceived: () => {},
                triggerError: (error: string) => errors.push(error)
            });
        }
    };
    const transport = new ChatTransport(app, store);
    return {
        app,
        tools,
        errors,
        streams,
        writes,
        context,
        options,
        store,
        transport,
        finish: async () => {
            await response;
        },
        generations: () => generations,
        refreshes: () => refreshes,
        setPacket: (value: any) => {
            packet = value;
        }
    };
}

test('a send uses the same validated tool/settings snapshot for dispatch and persisted metadata', async () => {
    const f = fixture();
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, []);
    assert.equal(f.streams.length, 1);
    assert.deepEqual(f.streams[0].tools, ['capability:web_search:search:{"limit":3}']);
    assert.deepEqual(f.writes.at(-1).metadata.tools, f.streams[0].tools);
    assert.equal(f.generations(), 0);
});

test('a stream error carrying a tool code shows the translated tool message', async () => {
    const f = fixture();
    f.setPacket({ type: 'error', isDone: true, code: 'TOOL_UNAVAILABLE', content: 'The selected tool is currently unavailable.' });
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, ['chat.tools.unavailable']);
});

test('a stream error carrying a model code shows the translated model message', async () => {
    const f = fixture();
    f.setPacket({ type: 'error', isDone: true, code: 'MODEL_UNAVAILABLE', content: 'The selected model is no longer available.' });
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, ['chat.page.modelNotAvailable']);
});

test('a stream error carrying a stream code shows the translated message', async () => {
    const f = fixture();
    f.setPacket({ type: 'error', isDone: true, code: 'PROVIDER_BUSY', content: 'The AI provider is busy. Please try again in a moment.' });
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, ['chat.errors.providerBusy']);
});

test('a send whose model is no longer known fails with the translated model message', async () => {
    const f = fixture();
    f.context.model = { current: { ...model, model_id: 'missing-model' } };
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, ['chat.page.modelNotAvailable']);
    assert.deepEqual(f.streams, []);
    assert.deepEqual(f.writes, []);
    assert.equal(f.generations(), 0);
});

/** Puts the fixture's composer into regen mode for `messageId`, as `ChatRegenMode.enter` leaves it. */
function enterRegen(f: ReturnType<typeof fixture>, messageId: string, pickedParticipant: any = null) {
    f.context.mode = {
        isEdit: false,
        isThread: false,
        isRegen: true,
        getState: () => ({ messageId, originalMessage: 'Original answer', pickedParticipant })
    };
}

test('a tool-free regenerate may switch to a model without tool calling', async () => {
    const f = fixture([]);
    enterRegen(f, '2');
    f.context.model = { current: noToolCallingModel };
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, []);
    assert.equal(f.streams.length, 1);
    assert.equal(f.streams[0].model, noToolCallingModel.model_id);
    assert.deepEqual(f.streams[0].tools, []);
    assert.equal(f.writes.at(-1).model, noToolCallingModel.model_id);
});

test('a regenerate claimed through the chatSend hook runs the hook-resolved run, not the composer selection', async () => {
    const f = fixture();
    const regenMessage = {
        message_id: '2',
        message_role: 'assistant',
        model: model.model_id,
        content: { text: 'Original answer', attachments: [] },
        metadata: { tools: ['capability:web_search:search'], params: { temperature: 0.2 } }
    };
    f.store.findMessage = (_slug: string, messageId: string) => (messageId === '2' ? regenMessage : null);
    enterRegen(f, '2');
    // The handler sees the re-run message and claims the run.
    f.app.hooks.apply = (name: string, value: any, ctx: any) =>
        name === 'chatSend' && ctx.regenMessage === regenMessage ?
            { ...value, assistantHandle: 'tutor', model: model.model_id, tools: [], params: { temperature: 0.9 } }
        :   value;

    await f.transport.sendMessage(f.options);
    await f.finish();

    assert.equal(f.streams.length, 1);
    assert.equal(f.streams[0].assistantHandle, 'tutor');
    assert.deepEqual(f.streams[0].tools, []);
    assert.deepEqual(f.streams[0].params, { temperature: 0.9 });
    const write = f.writes.at(-1);
    assert.deepEqual(write.metadata.tools, []);
    assert.deepEqual(write.metadata.params, { temperature: 0.9 });
});

test('a thread run branches from its trunk message: no other turns and not the trunk answer', async () => {
    const f = fixture();
    // A conversation: turn 1, its thread, the trunk question 2.000, its answer 3.000,
    // and two replies in thread 2. The thread opened on the question.
    f.store.messagesFor = () => [
        {message_id: '1.000', message_role: 'user', content: {text: 'earlier question', attachments: []}},
        {message_id: '1.001', message_role: 'assistant', content: {text: 'earlier thread reply', attachments: []}},
        {message_id: '2.000', message_role: 'user', content: {text: 'trunk question', attachments: []}},
        {message_id: '3.000', message_role: 'assistant', content: {text: 'the answer the trunk got', attachments: []}},
        {message_id: '2.001', message_role: 'user', content: {text: 'thread reply one', attachments: []}},
        {message_id: '2.002', message_role: 'assistant', content: {text: 'thread answer one', attachments: []}},
        {message_id: '2.003', message_role: 'assistant', content: {text: 'thread answer two', attachments: []}}
    ] as any;

    enterRegen(f, '2.003');
    await f.transport.sendMessage(f.options);
    await f.finish();

    const texts = f.streams[0].messages.slice(1).map((entry: any) => entry.content?.text);
    // The run sees its trunk and the thread's earlier messages only.
    assert.deepEqual(texts.filter(Boolean), ['trunk question', 'thread reply one', 'thread answer one']);
    // No inheritance of the surrounding conversation — not the earlier turn, not the
    // other thread, and not the answer the trunk question got in the main log (that
    // answer lives under the next whole id and never belongs to the thread).
    assert.equal(texts.some((text: any) => text === 'earlier question' || text === 'earlier thread reply' || text === 'the answer the trunk got'), false);
});

test('a thread opened on a response keeps the response but not the question that prompted it', async () => {
    const f = fixture();
    f.store.messagesFor = () => [
        {message_id: '2.000', message_role: 'user', content: {text: 'the question', attachments: []}},
        {message_id: '3.000', message_role: 'assistant', content: {text: 'the response', attachments: []}},
        {message_id: '3.001', message_role: 'user', content: {text: 'follow-up in the thread', attachments: []}},
        {message_id: '3.002', message_role: 'assistant', content: {text: 'thread answer', attachments: []}}
    ] as any;

    enterRegen(f, '3.002');
    await f.transport.sendMessage(f.options);
    await f.finish();

    const messages = f.streams[0].messages;
    // The thread's history opens with the assistant response it was started from.
    assert.equal(messages.length, 3);
    assert.equal(messages[1].role, 'assistant');
    assert.equal(messages[1].content.text, 'the response');
    assert.equal(messages[2].content.text, 'follow-up in the thread');
    assert.equal(messages.some((entry: any) => entry.content?.text === 'the question'), false);
});

test('a short thread keeps its anchoring trunk message under the history cap', async () => {
    const f = fixture();
    f.store.messagesFor = () => [
        {message_id: '2.000', message_role: 'user', content: {text: 'trunk question', attachments: []}},
        {message_id: '2.001', message_role: 'user', content: {text: 'thread reply one', attachments: []}},
        {message_id: '2.002', message_role: 'assistant', content: {text: 'thread answer one', attachments: []}},
        {message_id: '2.003', message_role: 'assistant', content: {text: 'thread answer two', attachments: []}}
    ] as any;

    enterRegen(f, '2.003');
    await f.transport.sendMessage(f.options);
    await f.finish();

    const messages = f.streams[0].messages;
    // System prompt + trunk + the thread's messages before the regenerated one.
    assert.equal(messages.length, 4);
    assert.equal(messages[1].content.text, 'trunk question');
    assert.equal(messages[2].content.text, 'thread reply one');
    assert.equal(messages[3].content.text, 'thread answer one');
});

test('a thread-mode send persists the reply into the thread and streams trunk plus replies', async () => {
    const f = fixture();
    f.context.mode = {
        isEdit: false,
        isThread: true,
        isRegen: false,
        getState: () => ({threadId: '2'})
    };
    f.store.messagesFor = () => [
        {message_id: '2.000', message_role: 'user', content: {text: 'trunk question', attachments: []}},
        {message_id: '2.001', message_role: 'assistant', content: {text: 'thread answer one', attachments: []}}
    ] as any;
    // The just-persisted thread reply joins the store before the run streams.
    const persist = f.store.persistMessage;
    f.store.persistMessage = async (slug: string, value: any) => {
        const saved = await persist(slug, value);
        if (!value.isAi) f.store.messagesFor = () => [
            {message_id: '2.000', message_role: 'user', content: {text: 'trunk question', attachments: []}},
            {message_id: '2.001', message_role: 'assistant', content: {text: 'thread answer one', attachments: []}},
            {message_id: '2.002', message_role: 'user', content: {text: value.__plainText, attachments: []}}
        ] as any;
        return saved;
    };

    await f.transport.sendMessage(f.options);
    await f.finish();

    assert.deepEqual(f.errors, []);
    // The user reply is persisted into the thread…
    assert.equal(f.writes[0].isAi, false);
    assert.equal(f.writes[0].threadId, 2);
    // …and the run sees trunk + earlier reply + the new reply, with the thread index set.
    assert.equal(f.streams.length, 1);
    assert.equal(f.streams[0].threadIndex, 2);
    const texts = f.streams[0].messages.slice(1).map((entry: any) => entry.content?.text);
    assert.deepEqual(texts.filter(Boolean), ['trunk question', 'thread answer one', 'Keep this draft']);
});

test('a regen-mode send re-runs the reply in place without persisting a user message', async () => {
    const f = fixture();
    f.context.mode = {
        isEdit: false,
        isThread: false,
        isRegen: true,
        getState: () => ({messageId: '2.003', originalMessage: 'Original answer', pickedParticipant: null})
    };

    await f.transport.sendMessage(f.options);
    await f.finish();

    assert.deepEqual(f.errors, []);
    assert.equal(f.streams.length, 1);
    // The assistant reply is replaced in place: update flag, thread and id derived
    // from the regenerated message's W.DDD id — and no user message was shown or
    // persisted (only the AI write remains).
    assert.equal(f.streams[0].isUpdate, true);
    assert.equal(f.streams[0].messageId, '2.003');
    assert.equal(f.streams[0].threadIndex, 2);
    assert.equal(f.writes.length, 1);
    assert.equal(f.writes[0].isAi, true);
    assert.equal(f.writes[0].message_id, '2.003');
    assert.deepEqual(f.writes[0].metadata.tools, ['capability:web_search:search:{"limit":3}']);
});

test('a regen-mode send with a picked participant hands it to the chatSend hook', async () => {
    const f = fixture();
    f.context.mode = {
        isEdit: false,
        isThread: false,
        isRegen: true,
        getState: () => ({messageId: '2', originalMessage: 'Original answer', pickedParticipant: {id: 'assistant:tutor', handle: '@tutor', label: 'Tutor', description: ''}})
    };
    f.app.hooks.apply = (name: string, value: any, ctx: any) => name === 'chatSend' && ctx.regenParticipant
        ? { ...value, assistantHandle: 'tutor' }
        : value;

    await f.transport.sendMessage(f.options);
    await f.finish();

    assert.equal(f.streams.length, 1);
    assert.equal(f.streams[0].assistantHandle, 'tutor');
});

test('a regen-mode send whose composer tools the model cannot run aborts before dispatch', async () => {
    const f = fixture();
    f.context.mode = {
        isEdit: false,
        isThread: false,
        isRegen: true,
        getState: () => ({messageId: '2', originalMessage: 'Original answer', pickedParticipant: null})
    };
    f.context.model = {current: noToolCallingModel};

    await f.transport.sendMessage(f.options);

    assert.deepEqual(f.errors, ['chat.tools.unavailable']);
    assert.deepEqual(f.streams, []);
    assert.deepEqual(f.writes, []);
});

test(`a thread run sends only the last ${MESSAGE_HISTORY_CAP} thread messages to the model`, async () => {
    const f = fixture();
    const thread = [
        { message_id: '2.000', message_role: 'user', content: { text: 'trunk question', attachments: [] } },
        ...Array.from({ length: 23 }, (_, index) => ({
            message_id: `2.${String(index + 1).padStart(3, '0')}`,
            message_role: index % 2 === 0 ? 'user' : 'assistant',
            content: { text: `reply ${index + 1}`, attachments: [] }
        }))
    ];
    f.store.messagesFor = () => thread as any;
    enterRegen(f, '2.023');
    await f.transport.sendMessage(f.options);
    await f.finish();
    const messages = f.streams[0].messages;
    // System prompt + the capped history: trunk + replies 1..22 are 23 messages, the last 20 of which are replies 3..22.
    assert.equal(messages.length, 21);
    assert.equal(messages[0].role, 'system');
    assert.equal(messages[1].content.text, 'reply 3');
    assert.equal(messages.at(-1).content.text, 'reply 22');
    assert.equal(
        messages.some((entry: any) => entry.content?.text === 'trunk question'),
        false
    );
});

// The tests below come from the assistants branch and cover its additions to the transport.

for (const mode of ['new', 'existing', 'thread']) {
    test(`${mode} send uses the same validated tool/settings snapshot for dispatch and persisted metadata`, async () => {
        const f = fixture();
        if (mode === 'new') f.store.active = null;
        if (mode === 'thread') f.context.mode = {isEdit: false, isThread: true, getState: () => ({threadId: '2'})};
        await f.transport.sendMessage(f.options);
        await f.finish();
        assert.deepEqual(f.errors, []);
        assert.equal(f.streams.length, 1);
        assert.deepEqual(f.streams[0].tools, ['capability:web_search:search:{"limit":3}']);
        assert.deepEqual(f.writes.at(-1).metadata.tools, f.streams[0].tools);
        assert.equal(f.streams[0].threadIndex, mode === 'thread' ? 2 : 0);
        assert.equal(f.generations(), 0);
    });
}

test('send-time removal aborts before persistence and keeps the draft', async () => {
    const f = fixture();
    f.context.tools.reconcile = () => {f.context.tools.active = []; return true;};
    await f.transport.sendMessage(f.options);
    assert.equal(f.context.message, 'Keep this draft');
    assert.deepEqual(f.errors, ['chat.tools.accessDenied']);
    assert.deepEqual(f.streams, []);
    assert.deepEqual(f.writes, []);
});

test('revocation during attachment upload aborts without persisting the message or invoking a provider', async () => {
    const f = fixture();
    f.context.attachments.list = [{name: 'example.txt', type: 'text/plain'}];
    f.store.upload = async () => {f.tools.tools = []; return 'attachment-1';};
    await f.transport.sendMessage(f.options);
    assert.equal(f.context.message, 'Keep this draft');
    assert.deepEqual(f.errors, ['chat.tools.accessDenied']);
    assert.deepEqual(f.streams, []);
    assert.deepEqual(f.writes, []);
});

test('selected tools block during refresh while tool-free chat can continue', async () => {
    const selected = fixture();
    selected.tools.authorizationState = 'refreshing';
    await selected.transport.sendMessage(selected.options);
    assert.deepEqual(selected.errors, ['chat.tools.authorizationRefreshing']);
    assert.deepEqual(selected.writes, []);
    const plain = fixture([]);
    plain.tools.authorizationState = 'refreshing';
    await plain.transport.sendMessage(plain.options);
    await plain.finish();
    assert.equal(plain.streams.length, 1);
    assert.deepEqual(plain.errors, []);
});

test('a plain rerun of an assistant-authored reply replaces, not keeps, its author identity', async () => {
    const f = fixture();
    f.store.findMessage = () => ({
        message_id: '2', message_role: 'assistant', model: model.model_id,
        author: {username: 'tutor', name: 'Tutor', avatar_url: ''}, assistant: {name: 'Tutor', icon: 'T', handle: 'tutor'},
        content: {text: 'Original answer', attachments: []}, metadata: {tools: []}
    });
    enterRegen(f, '2');
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.equal(f.writes.length, 1);
    assert.equal('assistant' in f.writes[0].metadata, false);
    assert.equal(f.writes[0].model, model.model_id);
});

test('regenerating with an assistant whose model is gone names the assistant, not a tool', async () => {
    const f = fixture([]);
    // Stand-in for the assistants plugin's `chatSend` handler pinning the assistant's model.
    f.app.hooks.apply = (_name: string, value: any, ctx: any) => ctx.regenParticipant?.chatBinding === 'tutor'
        ? {...value, assistantHandle: 'tutor', model: 'retired-model', tools: []} : value;
    retireModel(f);
    enterRegen(f, '2', {id: 'assistant:tutor', handle: '@tutor', label: 'Tutor', description: '', chatBinding: 'tutor'});
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, ['chat.errors.assistantModelUnavailable']);
    assert.deepEqual(f.streams, []);
    assert.equal(f.generations(), 0);
});

for (const [code, key] of [['TOOL_ACCESS_DENIED', 'chat.tools.accessDenied'], ['TOOL_UNAVAILABLE', 'chat.tools.unavailable'], ['TOOL_OFFLINE', 'chat.tools.requiredOffline']] as const) {
    test(`stream ${code} is translated and never retried`, async () => {
        const f = fixture();
        f.setPacket({type: 'error', code, content: 'Do not show server text'});
        await f.transport.sendMessage(f.options);
        await f.finish();
        assert.deepEqual(f.errors, [key]);
        assert.equal(f.streams.length, 1);
        assert.equal(f.refreshes(), code === 'TOOL_ACCESS_DENIED' ? 1 : 0);
        assert.equal(f.writes.length, 1);
    });
}

test('actor change while a send is pending cannot dispatch the previous actor request', async () => {
    const f = fixture();
    f.context.attachments.list = [{name: 'example.txt', type: 'text/plain'}];
    f.store.upload = async () => {f.app.connection.userinfo.id = 2; return 'attachment-1';};
    await f.transport.sendMessage(f.options);
    assert.equal(f.context.message, 'Keep this draft');
    assert.deepEqual(f.errors, ['chat.tools.accessDenied']);
    assert.deepEqual(f.streams, []);
});

test('the legacy transport rejects stale tool choices before forwarding and preserves its draft', async () => {
    const f = fixture();
    let forwarded = 0;
    const transport = new OldUiBridgeTransport({triggerSendMessage: async () => {forwarded++;}} as any, f.app);
    f.tools.tools = [];
    await transport.sendMessage(f.options);
    assert.equal(forwarded, 0);
    assert.deepEqual(f.errors, ['chat.tools.accessDenied']);
    assert.equal(f.context.message, 'Keep this draft');
});

test('HTTP tool error codes use translated messages without returning server prose or retrying', async () => {
    const {ApiTransportError} = await import('../../../resources/js/kernel/api/errors.js');
    for (const [code, key] of [['TOOL_ACCESS_DENIED', 'chat.tools.accessDenied'], ['TOOL_UNAVAILABLE', 'chat.tools.unavailable'], ['TOOL_OFFLINE', 'chat.tools.requiredOffline']] as const) {
        const f = fixture();
        f.app.aiApi.stream = async function* () {
            throw new ApiTransportError(code === 'TOOL_ACCESS_DENIED' ? 403 : 422, [], {code, message: 'Server detail'}, 'Server detail');
        };
        await f.transport.sendMessage(f.options);
        await f.finish();
        assert.deepEqual(f.errors, [key]);
        assert.equal(f.writes.length, 1);
    }
});

test('real AiApi HTTP wrappers preserve denial codes and the client refreshes once without replay', async () => {
    const {ClientExtension} = await import('../../../resources/js/kernel/client/ClientExtension.svelte.js');
    const {EventExtension} = await import('../../../resources/js/kernel/events/EventExtension.js');
    const previous = {window: globalThis.window, document: globalThis.document, fetch: globalThis.fetch};
    Object.assign(globalThis, {window: {location: {origin: 'https://hawki.test'}}, document: {cookie: '', querySelector: () => null}});
    try {
        for (const [code, key] of [['TOOL_ACCESS_DENIED', 'chat.tools.accessDenied'], ['TOOL_UNAVAILABLE', 'chat.tools.unavailable'], ['TOOL_OFFLINE', 'chat.tools.requiredOffline']] as const) {
            const f = fixture();
            const client = new ClientExtension(new EventExtension().events);
            (client as any).connectionHandle.currentConnection = f.app.connection;
            client.ready(f.app);
            let refreshes = 0;
            let requests = 0;
            client.refreshConnection = async () => {refreshes++; return f.app.connection;};
            f.app.aiApi = client.client.aiApi;
            globalThis.fetch = async () => {requests++; return new Response(JSON.stringify({code, message: 'Server prose must stay hidden'}), {status: code === 'TOOL_ACCESS_DENIED' ? 403 : 422});};
            await f.transport.sendMessage(f.options);
            await f.finish();
            assert.deepEqual(f.errors, [key]);
            assert.equal(requests, 1);
            assert.equal(refreshes, code === 'TOOL_ACCESS_DENIED' ? 1 : 0);
        }
    } finally {Object.assign(globalThis, previous);}
});

for (const change of ['revocation', 'actor', 'model']) {
    test(`a message committed during ${change} is marked accepted and is never dispatched with stale choices`, async () => {
        const f = fixture();
        let commit!: () => void;
        const gate = new Promise<void>(resolve => {commit = resolve;});
        const persist = f.store.persistMessage;
        f.store.persistMessage = async (...args: any[]) => {await gate; return persist(...args);};
        const sending = f.transport.sendMessage(f.options);
        await new Promise(resolve => setImmediate(resolve));
        if (change === 'revocation') f.tools.tools = [];
        else if (change === 'actor') f.app.connection.userinfo.id = 2;
        else {
            const get = f.app.stores.get;
            f.app.stores.get = (name: string) => name === 'ai-models' ? {getOneById: () => null} : get(name);
        }
        commit();
        await sending;
        assert.equal(f.writes.length, 1);
        assert.equal(f.options.status.accepted, true);
        assert.deepEqual(f.errors, ['chat.tools.messageAccepted']);
        assert.deepEqual(f.streams, []);
        assert.equal(f.generations(), 0);
    });
}

async function legacySandbox(f: ReturnType<typeof fixture>, kind: 'chat' | 'room') {
    const {readFile} = await import('node:fs/promises');
    const vm = await import('node:vm');
    let submits = 0;
    const sandbox: any = {
        console, AbortController, TextDecoder, TextEncoder, Response, ReadableStream, setTimeout,
        window: {__: (key: string) => key, waitUntilReady: () => {},
            oldUiBridge: {bindAbortController: () => {}},
            userKeychain: {aiConvKey: {}, roomKeys: {'room-1': {roomKey: {}, aiKey: {}}}}},
        document: {querySelector: () => ({childElementCount: 1})},
        escapeHTML: (value: string) => value,
        encryptWithSymKey: async () => ({ciphertext: '', iv: '', tag: ''}),
        exportSymmetricKey: async () => new ArrayBuffer(0), arrayBufferToBase64: () => '',
        detectMentioning: (text: string) => ({filteredText: text}),
        uploadAttachmentQueue: async () => {},
        submitMessageToServer: async () => {submits++; return {content: {text: ''}};},
        addMessageToChatlog: () => ({dataset: {}}), scrollToLast: () => {},
        activeModule: kind === 'chat' ? 'chat' : 'groupchat'
    };
    vm.createContext(sandbox);
    for (const name of ['stream_functions.js', kind === 'chat' ? 'ai_chat_functions.js' : 'groupchat_functions.js']) {
        vm.runInContext(await readFile(new URL(`../../../public/js/${name}`, import.meta.url), 'utf8'), sandbox);
    }
    vm.runInContext(kind === 'chat' ? "activeConv = {slug: 'chat-1'};" : "activeRoom = {slug: 'room-1'};", sandbox);
    sandbox.createMessageLogForAI = () => [];
    f.context.type = kind === 'chat' ? 'aiConv' : 'room';
    f.context.containsAiHandle = true;
    f.context.mode.state = {is: 'default'};
    const transport = new OldUiBridgeTransport({triggerSendMessage: async (payload: any) => {
        if (kind === 'chat') await sandbox.sendMessageConv(payload);
        else await sandbox.onSendMessageToRoom(payload);
    }} as any, f.app);
    return {sandbox, transport, submits: () => submits};
}

for (const kind of ['chat', 'room'] as const) {
    test(`real legacy ${kind} upload handler rejects access revoked after bridge handoff`, async () => {
        const f = fixture();
        const legacy = await legacySandbox(f, kind);
        f.context.attachments.list = [{name: 'example.txt', type: 'text/plain'}];
        f.options.status.getFileUuid = () => null;
        f.options.status.clearFileIssue = () => {};
        legacy.sandbox.uploadAttachmentQueue = async () => {f.tools.tools = [];};
        await legacy.transport.sendMessage(f.options);
        assert.equal(legacy.submits(), 0);
        assert.deepEqual(f.errors, ['chat.tools.accessDenied']);
        assert.equal(f.options.status.accepted, false);
        assert.equal(f.context.message, 'Keep this draft');
    });

    test(`real legacy ${kind} encryption delay cannot dispatch another actor's request`, async () => {
        const f = fixture();
        const legacy = await legacySandbox(f, kind);
        legacy.sandbox.encryptWithSymKey = async () => {f.app.connection.userinfo.id = 2; return {ciphertext: '', iv: '', tag: ''};};
        await legacy.transport.sendMessage(f.options);
        assert.equal(legacy.submits(), 0);
        assert.deepEqual(f.errors, ['chat.tools.accessDenied']);
        assert.equal(f.options.status.accepted, false);
    });
}

test('legacy final dispatch validates the captured snapshot and translates stream errors with one refresh', async () => {
    const f = fixture();
    const legacy = await legacySandbox(f, 'chat');
    let handoff: any;
    const bridge = new OldUiBridgeTransport({triggerSendMessage: async (payload: any) => {handoff = payload;}} as any, f.app);
    await bridge.sendMessage(f.options);
    let requests = 0;
    let refreshes = 0;
    const packets: any[] = [];
    const attrs = {model: model.model_id, metadata: {tools: handoff.toolTransfers}, authorization: {
        ...handoff.authorization,
        refresh: () => {refreshes++;},
        request: async () => {requests++; return new Response(JSON.stringify({type: 'error', code: 'TOOL_ACCESS_DENIED', content: 'Server prose', isDone: true}) + '\n');}
    }};
    await legacy.sandbox.buildRequestObject(attrs, (packet: any) => {if (packet) packets.push(packet);});
    assert.equal(requests, 1);
    assert.equal(refreshes, 1);
    assert.equal(packets[0].content, 'chat.tools.accessDenied');
    f.tools.tools = [];
    await legacy.sandbox.buildRequestObject(attrs, () => {});
    assert.equal(requests, 1);
    assert.deepEqual(f.errors, ['chat.tools.accessDenied']);
});

for (const kind of ['chat', 'room'] as const) {
    test(`legacy ${kind} records acceptance when access changes during persistence`, async () => {
        const f = fixture();
        const legacy = await legacySandbox(f, kind);
        let writes = 0;
        legacy.sandbox.submitMessageToServer = async () => {writes++; f.tools.tools = []; return {content: {text: ''}};};
        await legacy.transport.sendMessage(f.options);
        assert.equal(writes, 1);
        assert.equal(f.options.status.accepted, true);
        assert.deepEqual(f.errors, ['chat.tools.messageAccepted']);
    });
}

test('legacy room regeneration revalidates after key export and preserves the original message', async () => {
    const {readFile} = await import('node:fs/promises');
    const vm = await import('node:vm');
    const f = fixture();
    const legacy = await legacySandbox(f, 'room');
    const message = {id: '2', dataset: {rawMsg: 'Original response'}, closest: () => ({id: '0'})};
    legacy.sandbox.document.getElementById = () => message;
    vm.runInContext(await readFile(new URL('../../../public/js/message_functions.js', import.meta.url), 'utf8'), legacy.sandbox);
    legacy.sandbox.exportSymmetricKey = async () => {f.tools.tools = []; return new ArrayBuffer(0);};
    let requests = 0;
    f.app.restApi = {fetch: async () => {requests++; throw new Error('Must not dispatch');}};
    f.context.mode.state = {is: 'regen', messageId: '2'};
    await legacy.transport.sendMessage(f.options);
    await f.finish();
    assert.equal(requests, 0);
    assert.deepEqual(f.errors, ['chat.tools.accessDenied']);
    assert.equal(message.dataset.rawMsg, 'Original response');
});

test('legacy tool-free AI requests still reject a removed model after the composer draft clears', async () => {
    const f = fixture([]);
    f.context.type = 'room';
    f.context.containsAiHandle = true;
    let payload: any;
    const bridge = new OldUiBridgeTransport({triggerSendMessage: async (value: any) => {payload = value;}} as any, f.app);
    await bridge.sendMessage(f.options);
    f.context.containsAiHandle = false;
    const get = f.app.stores.get;
    f.app.stores.get = (name: string) => name === 'ai-models' ? {getOneById: () => null} : get(name);
    assert.equal(payload.authorization.validate(), false);
    assert.deepEqual(f.errors, ['chat.tools.unavailable']);
});

test('legacy HTTP denial passes through the real client and translates without replay or duplicate refresh', async () => {
    const {ClientExtension} = await import('../../../resources/js/kernel/client/ClientExtension.svelte.js');
    const {EventExtension} = await import('../../../resources/js/kernel/events/EventExtension.js');
    const previous = {window: globalThis.window, document: globalThis.document, fetch: globalThis.fetch};
    Object.assign(globalThis, {window: {location: {origin: 'https://hawki.test'}}, document: {cookie: '', querySelector: () => null}});
    try {
        const f = fixture();
        const legacy = await legacySandbox(f, 'chat');
        const client = new ClientExtension(new EventExtension().events);
        (client as any).connectionHandle.currentConnection = f.app.connection;
        client.ready(f.app);
        let refreshes = 0;
        let requests = 0;
        client.refreshConnection = async () => {refreshes++; return f.app.connection;};
        f.app.restApi = client.client.restApi;
        globalThis.fetch = async () => {requests++; return new Response(JSON.stringify({code: 'TOOL_ACCESS_DENIED', message: 'Server prose'}), {status: 403});};
        let payload: any;
        await new OldUiBridgeTransport({triggerSendMessage: async (value: any) => {payload = value;}} as any, f.app).sendMessage(f.options);
        let error: Error | undefined;
        await legacy.sandbox.buildRequestObject({model: model.model_id, metadata: {tools: payload.toolTransfers}, authorization: payload.authorization}, () => {}, (value: Error) => {error = value;});
        assert.equal(error?.message, 'chat.tools.accessDenied');
        assert.equal(requests, 1);
        assert.equal(refreshes, 1);
    } finally {Object.assign(globalThis, previous);}
});

/** Points the fixture's model store at a catalog where `retired-model` is no longer offered. */
function retireModel(f: ReturnType<typeof fixture>) {
    const get = f.app.stores.get;
    f.app.stores.get = (name: string) => name === 'ai-models'
        ? {...get(name), getOneById: (id: string) => id === 'retired-model' ? null : model}
        : get(name);
}

test('a send addressed to an assistant whose model is gone names the assistant, not a tool', async () => {
    const f = fixture([]);
    // Stand-in for the assistants plugin's `chatSend` handler pinning the assistant's model.
    f.app.hooks.apply = (_name: string, value: any) => ({...value, assistantHandle: 'tutor', model: 'retired-model', tools: []});
    retireModel(f);
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, ['chat.errors.assistantModelUnavailable']);
    assert.deepEqual(f.streams, []);
});

for (const [code, key] of [
    ['PROVIDER_UNREACHABLE', 'chat.errors.providerUnreachable'],
    ['PROVIDER_BUSY', 'chat.errors.providerBusy'],
    ['GENERATION_FAILED', 'chat.errors.generationFailed'],
    ['SOME_FUTURE_CODE', 'chat.errors.generationFailed'],
    [null, 'chat.errors.generationFailed']
] as const) {
    test(`stream error ${code ?? 'without a code'} shows a translated message, never server prose`, async () => {
        const f = fixture();
        f.setPacket({type: 'error', ...(code ? {code} : {}), content: 'Do not show server text'});
        await f.transport.sendMessage(f.options);
        await f.finish();
        assert.deepEqual(f.errors, [key]);
        assert.equal(f.streams.length, 1);
    });
}

test('a server MODEL_UNAVAILABLE names the assistant for an assistant run and the model otherwise', async () => {
    const {ApiTransportError} = await import('../../../resources/js/kernel/api/errors.js');
    for (const [assistantHandle, key] of [['tutor', 'chat.errors.assistantModelUnavailable'], [null, 'chat.page.modelNotAvailable']] as const) {
        const f = fixture([]);
        f.app.hooks.apply = (_name: string, value: any) => ({...value, assistantHandle});
        f.app.aiApi.stream = async function* () {
            throw new ApiTransportError(422, [], {code: 'MODEL_UNAVAILABLE', message: 'Server detail'}, 'Server detail');
        };
        await f.transport.sendMessage(f.options);
        await f.finish();
        assert.deepEqual(f.errors, [key]);
    }
});

test('a server error without a known code never shows its raw text', async () => {
    const {ApiTransportError} = await import('../../../resources/js/kernel/api/errors.js');
    const f = fixture([]);
    f.app.aiApi.stream = async function* () {
        throw new ApiTransportError(500, [], {message: 'Server Error'}, 'Request failed with status 500: Server Error');
    };
    await f.transport.sendMessage(f.options);
    await f.finish();
    assert.deepEqual(f.errors, ['chat.page.requestFailed']);
});
