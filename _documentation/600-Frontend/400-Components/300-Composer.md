# Composer

The composer is the chat input area — the region where the user types a message, picks a model, attaches files, enables tools, and finally sends. All of that state lives in a single object called `ComposerContext`.

Source directory: `resources/js/plugins/core/modules/chat/components/composer/`

---

## Architecture Overview

`ComposerContext` is the single state container that every composer Svelte component reads from and writes to. Rather than one monolithic class, state is divided into focused _slice_ classes, each owning exactly one concern. Two additional derived-view slices (no mutable state of their own) provide computed properties consumed by the UI. A pluggable _mode_ system layers temporary overlays on top of that state, and a dedicated _send pipeline_ handles the HTTP/transport lifecycle.

### Slices

| Property | Class | Owns |
|---|---|---|
| `context.model` | `ModelSlice` | selected AI model |
| `context.modelParameters` | `ModelParameterSlice` | temperature / top_p (resets on model switch unless user-modified) |
| `context.tools` | `ToolSlice` | user-enabled tools for the request |
| `context.attachments` | `AttachmentSlice` | staged file attachments |
| `context.modelUsage` | `ModelUsageSlice` | derived: is the current model compatible with active tools/files? |
| `context.guard` | `GuardSlice` | derived: canSend, canChangeMode, disablesFeature() |
| `context.mode` | `ModeSlice` | active mode + transition lifecycle |

`ModelUsageSlice` and `GuardSlice` hold no mutable state — they are pure derived views and are never checkpointed.

---

## Getting the Context

### `useComposerContext()`

Call in any child composer component to retrieve the nearest `ComposerContext` from the Svelte context tree. Throws a descriptive error if no context is found, so missing wiring fails loudly during development.

```ts
import { useComposerContext } from '$plugins/core/modules/chat/components/composer/contexts/ComposerContext.svelte.js';

const context = useComposerContext();
```

### `createComposerContext(app, type, toastContext)`

Call once, in the composer root component. Constructs all slices, wires them together, subscribes to `OldUiBridge` events (model load, system prompt changes, mode enter/exit, write-access updates), and registers the context in the Svelte tree with `setContext`. Cleanup is handled automatically via `onDestroy`. The stores it needs (models, tools, system prompts, handle) are pulled from `app.stores`, so the fully-assembled `HawkiApp` must be passed in.

```ts
import { createComposerContext } from '$plugins/core/modules/chat/components/composer/contexts/ComposerContext.svelte.js';

const context = createComposerContext(app, 'aiConv', toastContext);
```

`type` is either `'aiConv'` (a dedicated AI conversation view) or `'room'` (a room chat where AI elements only appear when the message contains an `@handle` or regen mode is active).

This follows the standard HAWKI context pattern described in Basics → Svelte Components.

---

## Slices

### ModelSlice

`context.model`

Tracks the currently selected AI model and exposes derived capability flags the UI uses to show/hide controls.

| Member | Type | Notes |
|---|---|---|
| `current` | `AiModel` | The active model object. |
| `allowsFileUpload` | `boolean` (derived) | Shorthand for `model.settings.file_upload`. Use to show/hide the attachment button. |
| `allowsToolCalling` | `boolean` (derived) | Shorthand for `model.settings.tool_calling`. Use to show/hide the tool menu. |
| `hasVision` | `boolean` (derived) | `true` when the model accepts file uploads **and** lists `'image'` as a supported input type. |

**`set(model)`** — selects a new model. Accepts an `AiModel` object, a provider-qualified `model_id` string (`<provider_id>/<model_id>`), a numeric model `id`, or `null` (falls back to the "default" system model). On switch, sampling parameters reset to the new model's defaults unless the user had already modified them (`modelParameters.isModified`).

### ModelParameterSlice

`context.modelParameters`

Manages sampling parameters (`temperature`, `top_p`) for the next request.

| Member | Type | Notes |
|---|---|---|
| `list` | `Record<string, unknown>` | Current parameter values. |
| `defaults` | `Record<string, unknown>` (derived) | Global fallbacks (`temperature=0.7`, `top_p=0.9`) merged with model-specific defaults. |
| `modelDefaults` | `Record<string, unknown>` (derived) | Parameters declared by the current model definition from the server. |
| `isModified` | `boolean` (derived) | `true` when `list` differs from `modelDefaults` in any key or value. Checked by `ModelSlice.set()` before resetting on a model switch. |

**`get(key)`** — returns the current value for a parameter, falling back to model defaults then global defaults.

**`set(key, value)`** — sets a single parameter.

**`reset()`** — resets all parameters to `defaults` (model-specific values merged over global fallbacks).

**`intersects(other)`** — returns `true` when every key/value pair in `other` matches the current values. Useful for checking whether a preset is already active.

### AttachmentSlice

`context.attachments`

Manages files staged for the next message.

| Member | Type | Notes |
|---|---|---|
| `list` | `File[]` (derived) | All currently staged files. |
| `hasAny` | `boolean` (derived) | `true` when at least one file is staged. |
| `hasImages` | `boolean` (derived) | `true` when at least one staged file has an `image/*` MIME type. |
| `allowedMimeTypes` | `string[]` (derived) | MIME types permitted by server config. Use as the `accept` attribute on file inputs. |
| `allowedExtensions` | `string[]` (derived) | File extensions permitted by server config (e.g. `['pdf', 'png']`). |

**`add(file | FileList)`** — appends one file or all files from a `FileList`. Every supported file is added; unsupported or oversized files are skipped. Returns `true` when all files were accepted, or an array of `FileAttachmentIssue` objects for the skipped ones (the accepted files are still added).

```ts
const result = context.attachments.add(event.target.files);
if (result !== true) {
    result.forEach(issue => {
        if (issue.type === 'file_too_large') { /* ... */ }
        if (issue.type === 'unsupported_file_type') { /* ... */ }
    });
}
```

**`remove(file)`** — removes a specific file by reference.

**`clear()`** — removes all staged files and clears all assigned UUIDs.

**`assignUuid(file, uuid)`** — records the server-assigned UUID for a file after it has been uploaded. Called by the transport as each upload completes, not by components.

**`getAssignedUuid(file)`** — returns the assigned UUID, or `null` if the file has not been uploaded yet.

### ToolSlice

`context.tools`

Manages which tools the user has enabled for the next request.

| Member | Type | Notes |
|---|---|---|
| `active` | `AiTool[]` | Tools the user has explicitly enabled. De-duplicated by tool name. |
| `available` | `AiTool[] \| null` (derived) | Full set of tools the current model supports, or `null` if tool calling is disabled. |
| `availableCapabilities` | `AiToolCapability[] \| null` (derived) | Capability definitions for the current model, or `null` if tool calling is disabled. |

**`add(tool)`** — enables a tool by name or object. No-op if already active.

**`remove(tool)`** — disables a tool by name or object. No-op if not active.

**`clear()`** — disables all active tools.

**`canUse(tool)`** — returns `true` when the current model supports tool calling and the given tool is in the model's available tool list.

### ModelUsageSlice

`context.modelUsage`

Derived-only view — no mutable state, never checkpointed. Computes whether the selected model is compatible with the current tools and attachments, and why it isn't if not.

| Member | Type | Notes |
|---|---|---|
| `isValid` | `boolean` (derived) | `true` when the current model appears in `allUsable`. |
| `issues` | `ModelUsageIssue[]` (derived) | Reasons the current model cannot be used (empty = compatible). Issue types: `'no_tool_calling'`, `'no_file_upload'`, `'no_vision'`, `'missing_tools'`. |
| `allUsable` | `AiModel[]` (derived) | All models compatible with the current tools and attachments. Use to populate a "suggested models" list when `isValid` is `false`. |

Issues are suppressed (returns an empty array) when the mode disables model selection (`guard.disablesFeature('models')`) or when AI UI elements are not shown (`guard.showsAiUiElements === false`), since in those cases the user didn't choose the model and cannot change it.

### GuardSlice

`context.guard`

Derived-only view — no mutable state, never checkpointed. Centralises send-permission and mode-change-permission logic so individual components don't replicate those checks.

**`canSend`** (derived boolean) — composite gate that returns `true` only when all of the following hold:

1. `context.forcedActive` is `false`
2. `context.hasWriteAccess` is `true`
3. No send is currently active (`sendStatus?.active` is falsy)
4. `context.messageWithoutHandles` is non-empty after trimming
5. `context.modelUsage.issues` is empty
6. The active mode's own `canSend()` returns `true`

**`showsAiUiElements`** (derived boolean) — controls whether AI-related UI (model picker, tool menu, etc.) should be visible. Always `true` in `'aiConv'` type; in `'room'` type, `true` only when regen mode is active or `context.containsAiHandle` is `true`.

**`canChangeMode`** (derived boolean) — `false` while a send is active (`sendStatus?.active`), while `forcedActive` is set, or when the conversation has no write access.

**`disablesFeature(feature, disableWhileActive?)`** — two-layer check:

1. When `disableWhileActive` is `true` (the default) and the status is `sending` or `forcedActive` is set, returns `true` immediately.
2. Delegates to `context.mode.instance.disablesUiFeature(feature)` to let the active mode lock specific controls.

Pass `disableWhileActive: false` for features that should stay interactive during a send (e.g. allowing the user to see the model picker while a response streams).

Disableable features: `'models'`, `'settings'`, `'attachments'`, `'tools'`, `'input'`, `'suggestions'`.

### ModeSlice

`context.mode`

Manages the active composer mode and its enter/exit lifecycle.

| Member | Type | Notes |
|---|---|---|
| `is` | `string` (derived) | The key of the currently active mode: `'default'`, `'edit'`, `'thread'`, or `'regen'`. |
| `state` | `ComposerModeWithIs` | Persistent data returned by the mode's `enter()` call, tagged with `is`. |
| `instance` | `ChatModeInterface` | The active mode strategy object. |
| `exitAfterSend` | `boolean` (derived) | Whether the active mode should exit automatically after a message is sent. |
| `isDefault` | `boolean` (derived) | Shorthand for `is === 'default'`. |
| `isEdit` | `boolean` (derived) | Shorthand for `is === 'edit'`. |
| `isThread` | `boolean` (derived) | Shorthand for `is === 'thread'`. |
| `isRegen` | `boolean` (derived) | Shorthand for `is === 'regen'`. |

**`getState<T>(mode)`** — returns `state` narrowed to the type for `mode`. Throws if the current mode does not match — always guard with `is` first:

```ts
if (context.mode.is === 'edit') {
    const editState = context.mode.getState('edit');
    // editState.messageId, editState.originalMessage, editState.originalAttachments
}
```

**`enter(mode, data)`** — transitions to `mode`. Checks `guard.canChangeMode`, validates `canEnter()` on the new mode instance (showing an error toast for string returns), saves a checkpoint, then calls `enter()` on the mode instance to mutate context.

**`exit()`** — exits the current mode by restoring the checkpoint saved during `enter()`. This resets the entire context (message, model, tools, attachments, etc.) to its state before the mode was entered.

---

## Modes

The composer always has exactly one active mode. The default mode is `ChatDefaultMode` and is active from construction without any checkpoint being saved.

### Lifecycle

```
enter(mode, data)
  ├── guard.canChangeMode?          → show toast if blocked
  ├── mode.canEnter(context, data)  → silent abort (false) or error toast (string)
  ├── checkpointer.createCheckpoint(mode.allowsNestedModes())
  └── mode.enter(context, data)     → mode mutates context; returns state

exit()
  ├── guard.canChangeMode?          → silent abort if blocked
  └── checkpointer.restoreCheckpoint()
        → all slices + context reset to pre-enter state
        → mode.exit() called on the outgoing instance
```

### Mode Table

| Mode key | Class | Purpose |
|---|---|---|
| `default` | `ChatDefaultMode` | Normal compose; stays active after send (`exitAfterSend = false`) |
| `edit` | `ChatEditMode` | Edit a past user message; locks model, settings, and tools UI; blocks send until message or attachments change |
| `thread` | `ChatInThreadMode` | Compose inside a thread; allows nested edit/regen modes; stays active after send |
| `regen` | `ChatRegenMode` | Regenerate an assistant reply; pre-fills model, params, and tools from the original message; locks attachments, input, and suggestions; the model picker becomes the re-run's pick surface |

`ChatInThreadMode.allowsNestedModes()` returns `true`, which is what permits edit and regen to be entered while a thread is active — the thread checkpoint is preserved on the stack beneath the nested mode checkpoint.

### Mode Details

**`ChatDefaultMode`** — carries no state (`{}`). Never exits after send so the user can continue typing in the same session.

**`ChatEditMode`** — takes a `ChatMessage` as data. Pre-fills the composer with the original message text and reconstructs any attachments as `RemoteFile` references. Stored state: `{ messageId, originalMessage, originalAttachments }`. `canSend` returns `false` until the message text or attachment list has changed from the original. Disables `'models'`, `'settings'`, `'tools'` UI features.

**`ChatInThreadMode`** — takes a `threadId` string as data. Resets the composer on enter and focuses the input. Stored state: `{ threadId }`. Because `allowsNestedModes()` is `true`, the user can enter edit or regen mode for messages within the thread without losing the thread context.

**`ChatRegenMode`** — takes a `ChatMessage` (must be an assistant message) as data. On enter, pre-fills the model (with a fallback toast when the original model is gone) and sampling parameters from `data.model` / `data.metadata.params`, and restores tools from `data.metadata.tools` (toasting about missing ones). Sets a placeholder message so `canSend` in `GuardSlice` passes the non-empty check. Disables `'attachments'`, `'input'`, `'suggestions'`. Exits after send. Stored state: `{ messageId, originalMessage, pickedParticipant }` — see [Regenerating a Reply](#regenerating-a-reply) for the send path and the pick surface.

### Writing a New Mode

Implement `ChatModeInterface` or extend `AbstractMode` (preferred — provides safe no-op defaults for all optional methods):

```ts
import { AbstractMode } from '$plugins/core/modules/chat/components/composer/contexts/modes/contracts/AbstractMode.js';
import type { ComposerContext } from '$plugins/core/modules/chat/components/composer/contexts/ComposerContext.svelte.js';

interface MyModeData { /* passed to enter() */ }
interface MyModeState { /* returned by enter(), persisted as context.mode.state */ }

export class ChatMyMode extends AbstractMode<MyModeData, MyModeState> {
    public enter(context: ComposerContext, data: MyModeData): MyModeState {
        // Mutate context for this mode's purpose
        context.reset();
        context.message = data.prefill ?? '';
        context.focusInput();
        return { /* state to keep */ };
    }

    // Override only what differs from AbstractMode defaults:
    // canEnter, canSend, disablesUiFeature, exitAfterSend, allowsNestedModes, exit
}
```

Then register it in the factory switch inside `createComposerContext()` in `ComposerContext.svelte.ts`:

```ts
const mode = new ModeSlice(
    checkpointer,
    toastContext,
    (mode) => {
        switch (mode) {
            case 'edit':   return new ChatEditMode();
            case 'thread': return new ChatInThreadMode();
            case 'regen':  return new ChatRegenMode(aiModelStore, toastContext, app.translator);
            case 'my':     return new ChatMyMode();  // ← add here
            default: throw new Error(`Unsupported mode ${mode}`);
        }
    },
    ...
);
```

Also add the new key to `ComposerModeRegistry` in `ModeSlice.svelte.ts` so `enter()` and `getState()` are properly typed.

---

## Threads

A conversation is a flat list of messages in the store; threads are a **view** over that list, driven entirely by the legacy `W.DDD` message-id scheme. `12.000` is the twelfth trunk message (a turn in the main log), `12.003` is the third reply in its thread. Both user messages and assistant answers in the main log are trunk messages — each gets its own whole number.

`utils/messageThreads.ts` groups the flat list into `ChatThreadGroup`s (trunk + nested replies) for rendering; `ChatMessage.svelte` renders each group's thread as an indented, collapsible panel. Any persisted message — question *or* response — can anchor a thread (`canThread` requires a parseable `W.000` id and no pending/streaming state).

### What the model sees

Thread runs do **not** inherit the surrounding conversation. `ChatTransport.messageHistory` selects exactly the messages whose id's whole number matches the thread:

```ts
.filter(message => {
    const [whole, decimal = 0] = message.message_id.split('.').map(Number);
    return threadId === 0 ? decimal === 0 : whole === threadId;
})
.slice(-MESSAGE_HISTORY_CAP);   // 20
```

So an AI run inside a thread receives the **system prompt + the trunk message + that thread's replies** (last 20) — nothing else:

| Thread opened on | In the run's context | Excluded |
|---|---|---|
| a question (`2.000`) | the question + the thread's replies | the answer that question received in the main log (it lives under the *next* whole id, `3.000`) |
| a response (`3.000`) | the response + the thread's replies | the question that prompted it (`2.000`) — the history opens with an assistant turn |

Details worth knowing:

- **No cross-thread or cross-turn inheritance**: earlier and later trunk turns, other threads, and the trunk's own main-log answer are all invisible to the run.
- **Consecutive user turns**: a fresh thread on a question opens with two user messages in a row (trunk + first reply). The backend merges them behind a `[[MESSAGE BOUNDARY]]` marker (`AlternatingMessageHistory`).
- **History cap**: only the last `MESSAGE_HISTORY_CAP` (20) thread messages travel per run — in a long thread the anchoring trunk message itself drops off, and the run starts mid-thread.
- **Regenerating inside a thread** cuts the history at the regenerated message (`beforeMessageId`), so the re-run sees only what came before it.

These rules are pinned by the transport tests in `tests/js/tools/transport.test.ts`.

---

## Regenerating a Reply

Regeneration is the composer's `regen` mode — clicking the regenerate action on an assistant message enters the mode (see `ChatRegenMode` above), and the send re-runs the reply **in place**.

### Flow

```
click regenerate on an assistant message
  └── mode.enter('regen', message)      → composer focused, snapshot pre-filled
        ├── model       ← message.model (fallback + toast when gone)
        ├── params      ← message.metadata.params
        └── tools       ← message.metadata.tools (toasts for missing ones)

model picker (while in regen mode)
  └── groups = hooks.apply('chatRegenerateGroups', providerSections, ctx)
        ├── plugin groups first — e.g. an "Assistants" section (rows without a
        │   model set `state.pickedParticipant`)
        └── provider sections — a model row is the plain re-run with that model

send
  └── ChatTransport.sendMessage (regen branch)
        ├── no optimistic message, user message is NOT persisted again
        ├── requestFromContext → chatSend hook → validatedToolSnapshot
        ├── thread + replace target derived from the message's W.DDD id
        └── streamAssistant replaces the message in place
```

### The pick surface

While the regen mode is active, `ModelPicker` swaps its regular sections (favourites + providers) for the result of the `chatRegenerateGroups` hook — core contributes the provider sections as regenerate groups, plugins may prepend participant groups (rendered via `AssistantRow`). Picking a participant row stores it on the mode state (`pickedParticipant`); the transport then hands it to the `chatSend` hook as `ctx.regenParticipant` (with the re-run message as `ctx.regenMessage`), where a plugin handler can claim the run. The handle travels on the wire as `payload.hawkiExtensions.assistant_handle` (`AiStreamRequest.assistantHandle`). Core registers no handler — an unclaimed pick stays a plain model re-run.

### Tool and model validation

The composer's live gating (`ModelUsageSlice` → send button + conflict picker) guards the configuration while the mode is active, and the transport re-validates at send time: the active tools pass `validatedToolSnapshot()` against the picked model, aborting with the translated `TOOL_*` messages when the model cannot reproduce the run's tool selection (tool calling off, tool not assigned, tool offline) instead of silently dropping it. A model that no longer resolves aborts with the translated `MODEL_UNAVAILABLE` message — client-side at send time, or as a stream error packet when the backend can no longer resolve it. On the stream, backend tool- and model-resolution failures and provider failures surface as coded error packets (`ClientErrorCode`: `TOOL_UNAVAILABLE`, `MODEL_UNAVAILABLE`, `PROVIDER_UNREACHABLE`, `PROVIDER_BUSY`, `GENERATION_FAILED`; the set the transport translates is `serverErrorCodes` in `kernel/ai/types.ts`) the transport translates — never exception detail.

---

## Checkpointing

Every stateful slice implements `CheckpointingInterface`:

```ts
interface CheckpointingInterface<T = unknown> {
    createCheckpoint(): T;
    restoreCheckpoint(checkpoint: T): void;
}
```

`ContextCheckpointer` coordinates snapshotting all slices simultaneously. `ComposerContext` itself also registers handlers with the checkpointer (for `message`, `systemPrompt`, and `sendStatus`). When `ModeSlice.enter()` fires, `ContextCheckpointer.createCheckpoint()` fans out to every registered handler, collecting a full-state snapshot. When `ModeSlice.exit()` fires, `restoreCheckpoint()` broadcasts the saved slices back to all handlers in order.

The checkpointer maintains a stack. The `allowsNested` flag on `createCheckpoint(allowsNested?)` controls whether a second call is permitted while a checkpoint is already on the stack. `ChatInThreadMode` passes `true`, which allows edit or regen to stack a second checkpoint on top of the thread's checkpoint without discarding it. All other modes pass `false` (the default), so subsequent `enter()` calls while a checkpoint exists are ignored.

Components and modes never need to know what each slice saves — the coordinator handles everything automatically.

---

## Key `ComposerContext` Properties and Methods

### State Properties

| Property | Type | Notes |
|---|---|---|
| `type` | `'aiConv' \| 'room'` | Readonly. Set at construction. Affects `guard.showsAiUiElements`. |
| `message` | `string` ($state) | The text currently in the input. Bind directly or set imperatively. |
| `messageWithoutHandles` | `string` (derived) | `message` with all `@handle` tokens stripped and whitespace normalised. Used by `guard.canSend` to detect actual content. |
| `handlesInMessage` | `string[]` (derived) | All *unique* `@handle` tokens found in `message` — each handle is listed once, however often it occurs (e.g. `['@hawki']`). See *Mentioning Assistants* below. |
| `containsAiHandle` | `boolean` (derived) | `true` when `handlesInMessage` is non-empty. |
| `sendStatus` | `SendMessageStatus \| null` (derived) | The active send operation, or `null` when idle. Cleared automatically once the response body resolves. |
| `systemPrompt` | `string` (getter/setter) | The system prompt for this session. Setting it propagates to `OldUiBridge` (suppressed when the bridge itself is loading a prompt). |
| `hasWriteAccess` | `boolean` ($state) | `false` for read-only conversations (archived, shared). Updated via `OldUiMessageHistory`. |
| `forcedActive` | `boolean` ($state) | When `true`, disables the composer UI. Set externally by processes that need to occupy the composer (e.g. a background file upload). |

### Methods

**`send()`** — starts a send operation. Returns `null` without any side effects when `guard.canSend` is `false`. On success, creates a `SendMessageStatus`, stores it on `sendStatus`, and clears `sendStatus` automatically once `response.body` resolves. Returns the `SendMessageStatus` to the caller.

**`clear()`** — called after a successful send. Clears `message` (preserving any `@handle` tokens so the user can keep chatting with the same AI without re-tagging) and clears `attachments`. Does **not** reset model, parameters, tools, or mode.

**`reset(withCheckpoint?)`** — full reset back to initial state: empties `message`, clears `attachments`, resets parameters, clears tools, restores `systemPrompt` to the initial value, and nulls `sendStatus`. When `withCheckpoint` is `true`, also calls `checkpointer.restoreCheckpoint()` which exits any active mode.

**`addHandleToMessage(handle)`** — makes `handle` the message's one assistant handle, *replacing* any handle already present (see *Mentioning Assistants* below), then calls `focusInput()`.

**`removeHandleFromMessage(handle)`** — removes every occurrence of `handle` from `message`, leaving the rest of the text untouched, then calls `focusInput()`. The counterpart of `addHandleToMessage`.

**`focusInput()`** — imperatively requests focus on the textarea. Called by modes after pre-filling the message so the cursor lands in the input.

**`onFocusInput(handler)`** — registers a handler that fires whenever `focusInput()` is called. Returns an unsubscribe function. Typically called by the textarea component:

```ts
onMount(() => {
    return context.onFocusInput(() => textarea.focus());
});
```

---

## Mentioning Assistants

The default system configuration has a single ai assistant as configured by `AI_MENTION_HANDLE`.

The composer allows to add ai assistants from other plugins which comes with some contract boundaries. 
A message addresses **at most one assistant at a time**. The `@handle` token lives in `ComposerContext.message` — the message text is the single source of truth. The textarea never displays the token (`ComposerTextarea` strips handles for display and re-attaches them on every edit); `MentionChips` renders one chip per addressed assistant in the composer's top row instead.

Handles reach the message through three routes, all with the same outcome — the handle becomes the message's *one* assistant handle, replacing any handle already present:

1. **The caret popup** — typing `@` at a word boundary opens `AssistantMentionPopup` at the caret; further typing filters the taggable assistants by name, ArrowUp/ArrowDown + Enter/Tab pick one. Re-picking the row of an assistant that is already tagged keeps it tagged.
2. **The assistant menu** — the `@`-button dropdown (`AssistantMenu`). Its rows behave as checkboxes: unchecking a row removes the handle.
3. **Typing the handle out in full** — the moment a typed `@token` matches a known handle, it is applied just like a popup pick.

Removal happens through a chip's remove button or by unchecking the row in the assistant menu. The AI itself — the configured mention handle, e.g. `@hawki` — never renders a chip: addressing it is signaled by the model/settings controls appearing in the composer's top row (`ChatComposer`'s `showAiMentionHandleControls`), and its checked row in the assistant menu is where it gets untagged.

**Recognition rules.** Only handles of *registered* assistants — the `ai-handle` store's entries — are recognized as mentions. Any other `@token` stays plain message text, typed or pasted: an unknown `@nonexistingAssistant`, or the human `@mentions` inside pasted chat logs, never becomes a chip and is sent verbatim. A recognized handle must also be a whole token delimited by whitespace or the start/end of the text — `@test:` (log quoting), `(@test)` and `user@test` do not match. Two further carve-outs: text pasted beyond 1000 characters is attached as a `.txt` file instead of being inserted, bypassing mention processing entirely; and while a typed token at the end of the input could still grow into a longer handle (`@test` while `@test2` exists), it stays text until terminated, so typing the longer handle is not cut short. Known limitation: whitespace-delimited occurrences of *known* handles inside pasted text are still consumed as live mentions — all of them are stripped from the text and the last one becomes the addressed assistant.

`handlesInMessage` lists each handle **once**, however often it occurs in the message text. `MentionChips` keys its rendered chips by handle, so a duplicate entry would crash the keyed `each` (`each_key_duplicate`) — the dedupe is what keeps a hand-typed or pasted double mention (`"@test hello @test"`) renderable. After a successful send, `clear()` deliberately keeps the handle so the user keeps talking to the same assistant without re-tagging.

---

## Send Pipeline

### Flow

```
context.send()
  └── guard.canSend?  → return null if false
      └── MessageSender.send(context)
            ├── Creates SendMessageStatus (+ response Promise)
            ├── Creates SendMessageResponse (write surface)
            └── transport.sendMessage(opt)
                  ├── opt.waitForResponse(handler)     ← streaming
                  │     handler receives SendMessageResponse
                  │     handler calls response.triggerBodyChunk(chunk) for each chunk
                  │     handler calls response.triggerReceived() when done
                  │       or response.triggerError(msg) on failure
                  ├── opt.setResponse(body)             ← non-streaming
                  └── opt.setResponseFailed(error)      ← failed send

UI observes:
  context.sendStatus          — the SendMessageStatus
  context.sendStatus.response — Promise<ResponseReader>
  responseReader.onBodyChunk  — subscribe to streaming chunks
  responseReader.body         — Promise<ResponseBody> resolves when complete
```

### `SendMessageStatus` States

| State | Meaning |
|---|---|
| `sending` | Request is being transmitted. |
| `responding` | Transport acknowledged; waiting for the full response body (may be streaming). |
| `received` | Complete response has arrived. |
| `failed` | A send or file error occurred. |

Boolean shorthands:

| Property | True when |
|---|---|
| `active` | `sending` or `responding` — use to disable the send button |
| `done` | `received` or `failed` |
| `sending` | Transmitting only |
| `responding` | Receiving only |
| `failed` | Error occurred |
| `received` | Success, body complete |

The status also tracks per-file upload progress (`getFileProgress(file)`), per-file errors (`getFileIssue(file)`), and non-file send errors (`sendIssues`).

### `ResponseReader`

The read-only subscriber view of `SendMessageResponse`. The UI receives this through `sendStatus.response` (a `Promise<ResponseReader>`):

```ts
const status = context.send();
if (!status) return;

const reader = await status.response;

// Subscribe to streaming chunks
reader.onBodyChunk((chunk) => appendToDisplay(chunk));

// Or wait for the full body
const body = await reader.body;

// Abort mid-stream if the transport supports it
if (reader.canAbort) reader.abort();
```

`ResponseReader` exposes: `onBodyChunk`, `onReceived`, `onError`, `onDone`, `abort`, `body`, `received`, `aborted`, `done`, `canAbort`, `bodyIsStream`.

---

## Implementing a New Transport

To replace or add a transport, implement `MessageSenderTransportInterface`:

```ts
interface MessageSenderTransportInterface {
    sendMessage(opt: MessageSenderTransportOptions): Promise<void>;
}
```

`opt` contains:

| Field | Type | Notes |
|---|---|---|
| `context` | `ComposerContext` | Full context snapshot for the send. |
| `status` | `SendMessageStatus` | Use to report file progress (`setFileProgress`), file UUIDs (`setFileUuid`), and file/send errors (`addFileIssue`, `addSendIssue`). |
| `setResponse(body)` | callback | Call once for a non-streaming response. |
| `setResponseFailed(error)` | callback | Call if the send itself fails before a response is available. |
| `waitForResponse(handler)` | callback | Call for streaming responses. The handler receives the `SendMessageResponse` write surface. Push chunks with `triggerBodyChunk()`, finalize with `triggerReceived()` or `triggerError()`. Only one call per send is allowed. |

A minimal streaming transport skeleton:

```ts
export class MyTransport implements MessageSenderTransportInterface {
    async sendMessage(opt: MessageSenderTransportOptions): Promise<void> {
        const { context, status, waitForResponse } = opt;

        // Upload files first if needed
        for (const file of context.attachments.list) {
            const uuid = await this.uploadFile(file, (progress) => {
                status.setFileProgress(file, progress);
            });
            status.setFileUuid(file, uuid);
            context.attachments.assignUuid(file, uuid);
        }

        // Open the streaming connection and hand the write surface to MessageSender
        waitForResponse(async (response) => {
            const stream = await this.openStream(context);
            for await (const chunk of stream) {
                response.triggerBodyChunk(chunk);
            }
            response.triggerReceived();
        });
    }
}
```

Then pass your transport to `MessageSender` inside `createComposerContext()`:

```ts
const sender = new MessageSender(new MyTransport(/* deps */));
```

Current implementations: `OldUiBridgeTransport` (`contexts/sending/transport/OldUiBridgeTransport.ts`), which forwards requests to the legacy UI layer via `oldUiBridge.triggerSendMessage()`, and `ChatTransport` (`modules/chat/transport/ChatTransport.ts`), the chat module's own request-driven transport (conversation creation, streaming, regeneration — see [Threads](#threads) and [Regenerating a Reply](#regenerating-a-reply)).
