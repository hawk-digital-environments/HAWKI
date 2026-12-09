import type {AiMessage} from '$lib/kernel/ai/types.js';
import type {ChatMessage} from '$plugins/core/modules/chat/types.js';

export interface MessageHistoryOptions {
    /** The conversation's instructions, sent as the leading system message. */
    systemPrompt: string;
    /** `0` for the main conversation, otherwise the trunk message id whose thread is being answered. */
    threadId: number;
    /** Ends the history right before this message, e.g. when its answer is regenerated. An unknown id is ignored. */
    beforeMessageId?: string;
}

/**
 * Turns a conversation's messages into the message list `/req/streamAI` expects: the system
 * message followed by up to the last 20 messages of the chosen thread, each with the uuids of
 * its attachments. Messages still streaming and messages without text are left out.
 */
export function buildMessageHistory(messages: ChatMessage[], options: MessageHistoryOptions): AiMessage[] {
    const {systemPrompt, threadId, beforeMessageId} = options;
    const cutoff = beforeMessageId ? messages.findIndex(message => message.message_id === beforeMessageId) : messages.length;
    const selected = messages
        .slice(0, cutoff < 0 ? messages.length : cutoff)
        .filter(message => {
            const [whole, decimal = 0] = message.message_id.split('.').map(Number);
            return threadId === 0 ? decimal === 0 : whole === threadId;
        })
        .slice(-20);
    return [
        {role: 'system', content: {text: systemPrompt}},
        ...selected
            .filter(message => !message.isStreaming && message.content.text.trim())
            .map(message => ({
                role: message.message_role,
                content: {
                    text: message.content.text,
                    attachments: message.content.attachments.map(attachment => attachment.fileData.uuid)
                }
            }))
    ];
}
