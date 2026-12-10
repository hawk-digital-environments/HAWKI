import {describe, it} from 'node:test';
import assert from 'node:assert/strict';
import type {AiMessage} from '$lib/kernel/ai/types.js';
import type {ChatMessage} from '$plugins/core/modules/chat/types.js';
import {buildMessageHistory} from '$plugins/core/modules/chat/utils/messageHistory.js';

/** A persisted message whose attachments are the given file uuids. */
function message(messageId: string, role: ChatMessage['message_role'], text: string, uuids: string[] = []): ChatMessage {
    return {
        author: {username: 'ada', name: 'Ada', avatar_url: ''},
        completion: 1,
        content: {
            text,
            attachments: uuids.map(uuid => ({
                fileData: {uuid, name: 'photo.png', mime: 'image/png', type: 'image', url: '', category: 'private'}
            }))
        },
        created_at: '2026-12-09T10:00:00.000Z',
        message_id: messageId,
        message_role: role,
        metadata: {tools: null, params: null},
        model: null,
        updated_at: '2026-12-09T10:00:00.000Z'
    };
}

/** Trunk messages `from` to `to`, alternating between user and assistant and starting with a user message. */
function trunk(from: number, to: number): ChatMessage[] {
    const messages: ChatMessage[] = [];
    for (let whole = from; whole <= to; whole++) {
        messages.push(message(`${whole}.000`, whole % 2 === 1 ? 'user' : 'assistant', `message ${whole}`));
    }
    return messages;
}

/** The text of every message in a history, which is how these tests tell the messages apart. */
function texts(history: AiMessage[]): (string | null | undefined)[] {
    return history.map(item => item.content.text);
}

describe('buildMessageHistory', () => {
    it('starts with the system message and sends every user message with its attachment uuids', () => {
        const history = buildMessageHistory([
            message('1.000', 'user', 'What is this?', ['uuid-a']),
            message('2.000', 'assistant', 'A photo.'),
            message('3.000', 'user', 'And these?', ['uuid-b', 'uuid-c'])
        ], {systemPrompt: 'Be brief.', threadId: 0});

        // Regression: only the text used to be sent, so the model never saw an attachment.
        assert.deepEqual(history, [
            {role: 'system', content: {text: 'Be brief.'}},
            {role: 'user', content: {text: 'What is this?', attachments: ['uuid-a']}},
            {role: 'assistant', content: {text: 'A photo.', attachments: []}},
            {role: 'user', content: {text: 'And these?', attachments: ['uuid-b', 'uuid-c']}}
        ]);
    });

    it('leaves out messages that are still streaming or have no text', () => {
        const history = buildMessageHistory([
            message('1.000', 'user', 'Hello'),
            message('2.000', 'user', '   ', ['uuid-a']),
            {...message('3.000', 'assistant', 'Still writing'), isStreaming: true}
        ], {systemPrompt: '', threadId: 0});

        assert.deepEqual(history, [
            {role: 'system', content: {text: ''}},
            {role: 'user', content: {text: 'Hello', attachments: []}}
        ]);
    });

    it('sends only the thread that is being answered', () => {
        const history = buildMessageHistory([
            ...trunk(1, 4),
            message('5.000', 'user', 'Start a thread'),
            message('5.001', 'user', 'A reply', ['uuid-d']),
            message('5.002', 'assistant', 'An answer'),
            ...trunk(6, 7)
        ], {systemPrompt: 'Be brief.', threadId: 5});

        assert.deepEqual(texts(history), ['Be brief.', 'Start a thread', 'A reply', 'An answer']);
        assert.deepEqual(history[2].content.attachments, ['uuid-d']);
    });

    it('ends before the message whose answer is regenerated', () => {
        const messages = trunk(1, 4);
        const expected = ['', 'message 1', 'message 2', 'message 3'];

        assert.deepEqual(texts(buildMessageHistory(messages, {systemPrompt: '', threadId: 0, beforeMessageId: '4.000'})), expected);
        // An id that is not in the conversation leaves the history whole.
        assert.deepEqual(texts(buildMessageHistory(messages, {systemPrompt: '', threadId: 0, beforeMessageId: '99.000'})), [...expected, 'message 4']);
    });

    it('sends at most the last 20 messages', () => {
        const history = buildMessageHistory(trunk(1, 25), {systemPrompt: '', threadId: 0});

        assert.equal(history.length, 21);
        assert.deepEqual([history[1].content.text, history.at(-1)?.content.text], ['message 6', 'message 25']);
    });
});
