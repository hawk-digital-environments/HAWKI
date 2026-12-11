import type {ChatMessage} from '$plugins/core/modules/chat/types.js';
import {type ComposerContext} from '$plugins/core/modules/chat/components/composer/contexts/ComposerContext.svelte.js';
import type {ToastContext} from '$lib/components/ui/toast/ToastContext.svelte.js';
import type {DisabledChatFeature} from '$plugins/core/modules/chat/components/composer/contexts/slices/GuardSlice.svelte.js';
import type {ChatDefaultModeState} from '$plugins/core/modules/chat/components/composer/contexts/modes/ChatDefaultMode.js';
import {AbstractMode} from '$plugins/core/modules/chat/components/composer/contexts/modes/contracts/AbstractMode.js';
import type {AiModelStore} from '$plugins/core/stores/AiModelStore.svelte.js';
import type {Translator} from '$lib/kernel/localization/translator.js';
import type {AiAssistant} from '$plugins/core/stores/AiHandleStore.svelte.js';

export interface ChatRegenModeState {
    messageId: string;
    originalMessage: string;
    /**
     * Participant picked for the re-run through the model picker's regenerate
     * groups (see the `chatRegenerateGroups` hook) — e.g. an assistant row a
     * plugin contributed. `null` keeps the plain model run; the transport
     * hands it to the `chatSend` hook as `regenParticipant`, where a handler
     * claims it. Mutated in place by the picker (the state lives in a
     * `$state` proxy, so the change is reactive).
     */
    pickedParticipant: AiAssistant | null;
}

/**
 * Mode for regenerating an assistant reply.
 *
 * Pre-fills the model and sampling parameters from the original message's
 * metadata so the regenerated reply uses the same configuration. If the
 * original model is no longer available, falls back to the default and shows
 * an info toast. Locks attachments, the message input, suggestions, and
 * assistant `@`-addressing — only model and parameter selection are exposed.
 * Exits after send.
 */
export class ChatRegenMode extends AbstractMode<ChatMessage, ChatRegenModeState> {
    constructor(
        private modelStore: AiModelStore,
        private toast: ToastContext,
        private translator: Translator
    ) {
        super();
    }

    public allowsNestedModes(): boolean {
        return false;
    }

    public canSend(context: ComposerContext, state: ChatRegenModeState): boolean {
        return true;
    }

    public exitAfterSend(context: ComposerContext, state: ChatDefaultModeState): boolean {
        return true;
    }

    public disablesUiFeature(feature: DisabledChatFeature): boolean {
        return ['attachments', 'input', 'suggestions', 'assistants'].includes(feature);
    }

    public canEnter(context: ComposerContext, data: ChatMessage): boolean | string {
        if (data.message_role !== 'assistant') {
            return this.translator.translate('chat.composer.regen.onlyAssistantMessages');
        }

        return true;
    }

    public enter(context: ComposerContext, data: ChatMessage): ChatRegenModeState {
        context.reset();

        if (data.model) {
            let model = this.modelStore.getModelByIdOrFallback(data.model);
            if (model.model_id !== data.model) {
                this.toast.info(this.translator.translate('chat.composer.regen.modelNotAvailable', {model: data.model, fallback: model.label}));
            }

            context.model.set(model);
        }

        if (typeof data.metadata?.params === 'object' && data.metadata?.params) {
            const params = data.metadata.params;
            if (typeof params.temperature === 'number') {
                context.modelParameters.set('temperature', params.temperature);
            }
            if (typeof params.top_p === 'number') {
                context.modelParameters.set('top_p', params.top_p);
            }
        }

        if (Array.isArray(data.metadata?.tools)) {
            data.metadata.tools.forEach((toolId: string) => {
                context.tools.setFromTransferString(toolId, (reason, toolName) => {
                    if (reason === 'tool_not_found') {
                        this.toast.info(this.translator.translate('chat.composer.regen.toolNotAvailable', {tool: toolName}));
                    } else if (reason === 'tool_not_available') {
                        this.toast.info(this.translator.translate('chat.composer.regen.toolNotAvailableForModel', {tool: toolName}));
                    }
                });
            });
        }

        // `GuardSlice.canSend` requires a non-empty message; regen mode disables the input
        // feature so the user never sees or edits this placeholder, but it still needs to be
        // set for the send button to become enabled.
        context.message = 'dummy';
        context.focusInput();

        return {
            messageId: data.message_id,
            originalMessage: data.content.text,
            pickedParticipant: null
        };
    }

    public exit(context: ComposerContext, state: ChatRegenModeState): void {
    }

}
