import assert from 'node:assert/strict';
import {test} from 'node:test';
import {toExportMessages} from '../../../resources/js/plugins/core/modules/chat/utils/exportConversation.js';
import type {ChatConversation, ChatMessage} from '../../../resources/js/plugins/core/modules/chat/types.js';

function message(role: 'user' | 'assistant', text: string, id: string, citations?: ChatMessage['citations']): ChatMessage {
    return {
        author: {username: 'tester', name: 'TheTester', avatar_url: ''},
        completion: 1,
        content: {text, attachments: []},
        created_at: '2026-12-23T12:07:00.000000Z',
        message_id: id,
        message_role: role,
        metadata: {tools: null, params: null},
        model: 'test-model',
        updated_at: '2026-12-23T12:07:00.000000Z',
        ...(citations ? {citations} : {})
    };
}

test('document markers export as document names, unknown ones stay as written, user text stays verbatim', () => {
    const conversation: ChatConversation = {
        name: 'Trip',
        slug: 'trip',
        system_prompt: '',
        assistant_handle: null,
        messages: [
            message('user', 'What do you need?', '1.000'),
            message('assistant', 'The form [[AB12D1]] lists it.', '2.000', [
                {url: 'https://example.test/form.pdf', title: 'Form.pdf', ranges: [], document: true, citeId: 'AB12D1'}
            ]),
            message('user', 'next step?', '3.000'),
            // Made no tool call: repeats the earlier marker, which the earlier
            // answer explains, and invents one, which nothing does.
            message('assistant', 'Route [[AB12D1]]: — an unknown one [[ZZ99D7]].', '4.000'),
            message('user', 'I typed [[D1]] myself', '5.000')
        ]
    };

    assert.deepEqual(
        toExportMessages(conversation).map(row => row.message),
        [
            'What do you need?',
            'The form [Form.pdf] lists it.',
            'next step?',
            'Route [Form.pdf]: — an unknown one [[ZZ99D7]].',
            'I typed [[D1]] myself'
        ]
    );
});
