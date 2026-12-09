/**
 * # Builder Context
 *
 * One assistant-builder session — the draft being edited, its autosave
 * pipeline, and the {@link BuilderValidatorContext} that judges it — scoped to
 * the component subtree that owns the build/edit flow.
 *
 * ## Why a context and not a module-level store
 *
 * The previous `assistantBuilderStore` (and its `validator`) were singletons
 * created at import time: allocated as soon as the module was pulled into the
 * bundle, alive for the whole session even outside the builder route, with no
 * owner to release them once the user leaves. A context instance is owned by
 * the component that calls {@link createBuilderContext} — created on mount,
 * garbage-collected on unmount — and can't be shared by two unrelated builder
 * sessions. Same rationale as `AssistantListContext`
 * (`modules/dashboard/contexts/AssistantListContext.svelte.ts`).
 *
 * ## Usage
 *
 * ```svelte
 * <!-- modules/builder/pages/advance/builderLayout.svelte — the owner -->
 * <script lang="ts">
 *     import { createBuilderContext } from '$plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js';
 *     import { useToastContext } from '$lib/components/ui/toast/ToastContext.svelte.js';
 *     import { useTranslator } from '$lib/app/hooks/useTranslator.svelte.js';
 *
 *     const { __ } = useTranslator();
 *     const builder = createBuilderContext(useToastContext(), __);
 *     onMount(() => builder.init());
 * </script>
 * ```
 *
 * ```svelte
 * <!-- any descendant — no props to thread through -->
 * <script lang="ts">
 *     import { useBuilderContext } from '$plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js';
 *     const builder = useBuilderContext();
 *     const nameError = $derived(builder.validator.errorFor('name'));
 * </script>
 * ```
 */
import { createStableContext } from '$lib/utils/stableContext.js';
import type { Assistant } from "$plugins/assistants/types/assistant/Assistant";
import type { Review } from "$plugins/assistants/types/assistant/Review";
import { ReleaseMode } from "$plugins/assistants/types/assistant/ReleaseMode";
import { ReviewStage } from "$plugins/assistants/types/assistant/ReviewStage";
import {
  assistantToApi,
  createEmptyAssistant,
  ASSISTANT_SETTING_KEYS
} from "$plugins/assistants/api/schemas/resources/assistants.schema";
import {avatarToApi} from "$plugins/assistants/api/schemas/resources/assistant-avatars.schema"
import {
  createAssistant,
  updateAssistant,
  deleteAssistant,
  requestAssistantRelease,
  getAssistantReview,
  updateAssistantSetting,
  createAssistantPrompts,
  removeAssistantPrompts,
  requestRemix,
  getAssistant,
  ASSISTANT_EDIT_INCLUDES,
} from "$plugins/assistants/api/resources/assistantsClient";
import {
  createOrUpdateAssistantAvatar
} from "$plugins/assistants/api/resources/assistantAvatarClient";

import { BuilderValidatorContext } from "./BuilderValidatorContext.svelte.js";
import { clone, valuesEqual, IDENTITY_KEYS, getMaxOutputTokensLimit, handleCandidates, firstFreeHandle, ensureAiCatalogsLoaded } from "./builderUtils.js";
import { fetchExistingHandles } from "$plugins/assistants/api/resources/assistantsClient.js";
import { rememberBuilderReturnPath } from "./builderReturn.js";
import {KNOWLEDGE_BASE_CAPABILITY, isAiToolAvailableFor} from "$plugins/core/stores/aiToolStoreData.js";
import {fulfillableTransfers} from "$plugins/core/modules/chat/components/composer/contexts/slices/toolSliceData.js";
import { ApiError } from "$plugins/assistants/api/errors";
import type {ToastContext} from "$lib/components/ui/toast/ToastContext.svelte.js";
import {useStore} from "$lib/app/hooks/useStore.svelte";
import {useApp} from "$lib/app/hooks/useApp.svelte";
import {valueToSlug} from "$lib/utils/strings.js";

export type BuilderMode = "init" | "create" | "edit" | "remix";

const INTENT_STORAGE_KEY = "assistant_builder_intent";

type BuilderIntent =
  | { type: "create" }
  | { type: "edit"; id: string }
  | { type: "remix"; id: string };

/**
 * Hands a builder request off across a route navigation: "open this
 * assistant for edit/remix", or "start a fresh assistant" (the sidebar's
 * "Erstellen" button — an explicit create, which discards any restored
 * session draft instead of resuming it).
 *
 * `BuilderContext` can only be created during its owning layout's component
 * *initialization* — `createContext`'s `set()` wraps Svelte's `setContext`,
 * which throws `set_context_after_init` when called from anywhere else, e.g.
 * an async `onclick` handler on an unrelated page (this is exactly what made
 * the assistant detail page's old `startRemix()`/`startEdit()` silently fail:
 * they called `createBuilderContext()` themselves, inside a click handler,
 * and the resulting error was swallowed by an empty `catch {}`).
 *
 * So a page that wants to jump straight into edit/remix can't create/own a
 * `BuilderContext` itself — it stashes the intent here right before
 * navigating to the builder route, and `BuilderContext.init()` (called from
 * the builder layout's own `onMount`, a valid place) picks it up via
 * {@link consumeBuilderIntent}.
 */
export function requestBuilderIntent(intent: BuilderIntent, origin?: string): void {
  sessionStorage.setItem(INTENT_STORAGE_KEY, JSON.stringify(intent));
  // Where the user is right now, so leaving the builder can return them
  // there (see `builderReturn.ts`). An entry point with no origin — the
  // sidebar's "Erstellen" — clears it instead.
  rememberBuilderReturnPath(origin ?? null);
}

function consumeBuilderIntent(): BuilderIntent | null {
  const raw = sessionStorage.getItem(INTENT_STORAGE_KEY);
  if (!raw) return null;
  sessionStorage.removeItem(INTENT_STORAGE_KEY);
  try {
    return JSON.parse(raw) as BuilderIntent;
  } catch {
    return null;
  }
}

export class BuilderContext {
  public constructor(
    private readonly toast: ToastContext,
    /** The translator's `__` function, resolved by the caller (component-init
     *  timing) rather than here, mirroring how `AssistantListContext` takes
     *  its `toast`/`app` dependencies as constructor params. */
    private readonly translate: (key: string) => string,
  ) {
    this.validator = new BuilderValidatorContext(() => this.draft, () => this.mode);
  }

  /** Judges whether {@link draft} is valid: completeness checks, session
   *  change-tracking, and inline server field errors. */
  readonly validator: BuilderValidatorContext;

  draft = $state<Assistant>(createEmptyAssistant());
  baseline = $state<Assistant>(createEmptyAssistant());

  /**
   * The assistant exactly as this session opened it.
   *
   * Distinct from {@link baseline}, which tracks the last *saved* state and
   * therefore absorbs every autosaved edit as it lands ({@link commitKeys}) —
   * by the time the user leaves, `baseline` has drifted to match `draft` and
   * no longer remembers what they started from. This one stays put for the
   * session's lifetime, and is what {@link revertToSessionOrigin} restores.
   */
  sessionOrigin = $state<Assistant>(createEmptyAssistant());

  mode = $state<BuilderMode>("create");

  /** True while `startNew()` is waiting on the server to mint the record. */
  loading = $state(false);
  error = $state<string | null>(null);

  private debounceTimer: ReturnType<typeof setTimeout> | null = null;
  private readonly DEBOUNCE_MS = 1000;
  /** Highest `-N` tried for a taken handle before the user has to pick one. */
  private readonly MAX_HANDLE_SUFFIX = 20;
  /** Set once the handle input was edited directly; such a handle is the
   *  user's own and is neither re-derived from the name nor suffixed. */
  private handleEdited = false;
  /** True while a handle derived from the name still awaits the server's
   *  verdict; the handle input stays empty until then and reveals the handle
   *  that was actually free. */
  handleChecking = $state(false);
  /** True while any changed handle — derived or typed — is on its way to the
   *  server; the handle input shows a spinner until the verdict is in. */
  handlePending = $state(false);

  private isNewDraft = false;

  /** The ai-tools the server currently holds (ids, sorted) — the save cycle
   *  compares its model-filtered payload against this to decide whether the
   *  `ai_tools` relationship needs (re)sending. See {@link effectiveAiTools}. */
  private lastSyncedAiToolIds: string[] = [];

  /** The capability transfer strings the server currently holds (sorted) —
   *  the same drift check for `capabilities`. See {@link effectiveCapabilities}. */
  private lastSyncedCapabilities: string[] = [];

  /** Set once {@link discardDraft} runs: mutes every reaction of the dying
   *  session — a save still in flight (or its `saveAgain` re-run) failing
   *  against the deleted record must not surface as a save error. */
  private discarded = false;

  /** Whether {@link discardDraft} has run: the session is dead, its draft
   *  deleted — e.g. the exit confirmation never needs to ask again. */
  get isDiscarded(): boolean {
    return this.discarded;
  }

  /** Set once the user saved/published from the Publish tab — see {@link isCommitted}. */
  private committed = false;

  /**
   * Whether the user has explicitly committed this session's outcome via the
   * Publish tab. The exit confirmation then has nothing left to ask: they
   * already said what should happen to the assistant.
   */
  get isCommitted(): boolean {
    return this.committed;
  }

  /** Serializes `updateServer`: an in-flight save plus a "run again" flag so
   *  two cycles never overlap and re-send the same diff. */
  private saving = false;
  private saveAgain = false;

  /** The save cycle currently in flight (if any) — awaited by
   *  {@link flushSave} to drain the pipeline. */
  private currentSave: Promise<void> = Promise.resolve();

  private app = useApp();
  private aiModelStore = useStore('ai-models');
  private aiToolStore = useStore('ai-tools');
  /** TODO: init what/for? */
  async init() {
    if (this.isNewDraft) {
      return;
    }
    this.mode = "init";

    const intent = consumeBuilderIntent();
    if (intent?.type === "create") {
      // "Erstellen" from the sidebar: always mint a fresh assistant instead
      // of resuming the session draft. startNew() reports its own failures,
      // so on one fall through to the restore path below (same degraded
      // behaviour as a failed edit/remix intent) without toasting twice.
      try {
        await this.startNew();
        return;
      } catch {
        // already toasted by startNew
      }
    } else if (intent) {
      try {
        if (intent.type === "edit") {
          await this.edit(intent.id);
        } else {
          await this.remix(intent.id);
        }
        return;
      } catch (err) {
        const apiErr = ApiError.from(err);
        this.toast.error(`Could not open the assistant. ${apiErr.userMessage}`);
        // Fall through to the normal restore-or-create path below.
      }
    }

    if (this.restoreFromSession()) {
      // Refresh review state from server
      if (this.draft.id) {
        void this.refreshReviewState();
      }
    } else {
      await this.startNew();
    }
  }

  async startNew(): Promise<void> {
    this.mode = "create";
    this.loading = true;
    this.error = null;
    this.isNewDraft = true;

    try {
      this.removeStoredData();

      const assistant = await createAssistant(createEmptyAssistant());
      this.begin(assistant, "create");
    } catch (err) {
      const apiErr = ApiError.from(err);
      this.error = apiErr.message;
      this.toast.error(`Could not create a new assistant. ${apiErr.userMessage}`);
    } finally {
      this.loading = false;
      if (this.error) {
        throw Error(this.error);
      }
    }
  }

  /**
   * Open one of the user's own assistants for editing. Refetches the assistant
   * with {@link ASSISTANT_EDIT_INCLUDES} — the privileged relationships the
   * owner-only edit path may load (knowledge files, prompts, setting values,
   * attached `ai_tools`), plus the same relationships the detail page loads.
   * The public detail page intentionally omits the privileged ones to avoid a
   * 403 for non-creators. Mirrors the fetch-then-begin shape of {@see remix}
   * and {@see startNew}.
   */
  async edit(id: string): Promise<void> {
    const detailed = await getAssistant(id, {
      include: [...ASSISTANT_EDIT_INCLUDES],
    });
    this.begin(detailed, "edit");
  }

  /** Start a remix: a fresh record seeded from another assistant, then tweaked. */
  async remix(id: string): Promise<void> {
    const remixAssistant = await requestRemix(id);
    this.begin(remixAssistant, "remix");
  }

  /** Install an assistant as the draft and snapshot an independent baseline. */
  private begin(assistant: Assistant, mode: BuilderMode): void {
    this.mode = mode;
    this.draft = clone(assistant);
    this.baseline = clone(assistant);
    this.sessionOrigin = clone(assistant);
    this.lastSyncedAiToolIds = (assistant.aiTools ?? []).map(t => t.id).sort();
    this.lastSyncedCapabilities = [...(assistant.capabilities ?? [])].sort();
    this.handleEdited = false;
    this.handleChecking = false;
    this.handlePending = false;
    this.setToSession();
    this.validator.init(this.draft);
  }

  /**
   * Whether this session minted the record it is working on. A create starts
   * from a fresh empty assistant and a remix from a server-side clone — both
   * are new records nobody has seen yet, so discarding one means deleting it
   * ({@link discardDraft}). An edit opened a record that already existed —
   * possibly published — which must never be deleted on the way out; its
   * discard reverts instead ({@link revertToSessionOrigin}).
   */
  get ownsDraftRecord(): boolean {
    return this.mode === "create" || this.mode === "remix";
  }

  /**
   * Whether anything has changed since this session opened the assistant —
   * including edits already autosaved, which {@link isDirty} (draft vs. last
   * save) no longer reports. Used to decide whether leaving an edit session
   * is worth confirming at all.
   */
  readonly hasSessionChanges = $derived.by(() => {
    for (const key of Object.keys(this.draft) as (keyof Assistant)[]) {
      if (IDENTITY_KEYS.has(key)) continue;
      if (!valuesEqual(this.draft[key], this.sessionOrigin[key])) return true;
    }
    return false;
  });

  /**
   * Puts the assistant back the way this session found it, on the server.
   *
   * Reuses the ordinary save pipeline rather than adding a second write path:
   * restoring the session-start snapshot over the draft makes every field the
   * user touched read as "changed" again — in the opposite direction — so
   * {@link flushSave} sends exactly the requests needed to undo them
   * (settings, starter prompts, avatar and the main PATCH alike).
   *
   * Never rejects; like {@link flushSave} a failure is reported by the
   * pipeline itself, and callers check {@link isDirty} to see whether the
   * revert actually landed.
   */
  async revertToSessionOrigin(): Promise<void> {
    if (this.debounceTimer !== null) {
      clearTimeout(this.debounceTimer);
      this.debounceTimer = null;
    }
    this.draft = clone(this.sessionOrigin);
    this.validator.clearError(
      ...(Object.keys(this.draft) as (keyof Assistant)[]),
    );
    this.setToSession();
    await this.flushSave();
  }

  /**
   * The `ai_tools` the server is allowed to hold right now: the draft's tools
   * filtered by what the currently selected model can actually fulfil
   * (knowledge-base tools are exempt — the Knowledge page owns them; the
   * internal file-knowledge tool itself is never attachable, see the
   * Knowledge page's file-knowledge tool from the public rag config). The draft itself keeps
   * every selection, so rows stay visible, toggled, and
   * covered by `ModelToolConflictPanel`'s warnings; unsupported attachments
   * merely never leave the builder — and become eligible for saving again
   * the moment a compatible model is chosen (`setModel` always schedules a
   * save, so the comparison in the save cycle re-evaluates on every switch).
   */
  private effectiveAiTools(): Assistant['aiTools'] {
    const tools = this.draft.aiTools ?? [];
    const model = this.aiModelStore.getOneById(this.draft.model);
    if (!model) {
      return tools;
    }
    return tools.filter(tool =>
      tool.capability_key === KNOWLEDGE_BASE_CAPABILITY
      || isAiToolAvailableFor(tool, model)
    );
  }

  /**
   * The capability transfer strings the server is allowed to hold right now:
   * the draft's strings filtered by what the currently selected model can
   * fulfil — {@link effectiveAiTools}' counterpart. The draft keeps every
   * selection (rows stay checked and `ModelToolConflictPanel` reports the
   * conflict); strings the model can't serve, or that no longer resolve,
   * merely never leave the builder.
   *
   * Returns null when there is nothing to judge against — no model selected,
   * or a tool catalog that could not be loaded (the save cycle tries first,
   * see `ensureAiCatalogsLoaded`). A loaded but empty catalog serves nothing.
   */
  private effectiveCapabilities(): string[] | null {
    const transfers = this.draft.capabilities ?? [];
    const model = this.aiModelStore.getOneById(this.draft.model);
    if (!model || this.aiToolStore.authorizationState !== 'ready') {
      return null;
    }
    return fulfillableTransfers(transfers, this.aiToolStore, model).sort();
  }

  readonly changedKeys = $derived.by(() => {
    const out = new Set<keyof Assistant>();
    for (const key of Object.keys(this.draft) as (keyof Assistant)[]) {
      if (IDENTITY_KEYS.has(key)) continue;
      if (!valuesEqual(this.draft[key], this.baseline[key])) out.add(key);
    }
    return out;
  });

  isChanged(key: keyof Assistant): boolean {
    return this.changedKeys.has(key);
  }

  /**
   * When the AI guide last filled each field (a fill counter per key). Fields
   * watch it to play their reveal (`AiFillReveal.svelte`); a fill made while a
   * field is on another step plays once that field is first seen.
   */
  aiFills = $state<Partial<Record<keyof Assistant, number>>>({});
  private aiFillCounter = 0;
  private readonly playedAiFills = new Map<keyof Assistant, number>();

  markAiFilled(keys: (keyof Assistant)[]): void {
    if (keys.length === 0) return;
    const fill = ++this.aiFillCounter;
    const next = { ...this.aiFills };
    for (const key of keys) next[key] = fill;
    this.aiFills = next;
  }

  /**
   * Fields the AI guide may write while a guide turn runs. They are locked
   * and marked "in use by builder" (`AiFillReveal.svelte`), so an edit made
   * meanwhile isn't overwritten by the guide's answer.
   */
  aiBusyFields = $state<ReadonlySet<keyof Assistant>>(new Set());

  setAiBusy(keys: Iterable<keyof Assistant>): void {
    this.aiBusyFields = new Set(keys);
  }

  isAiBusy(key: keyof Assistant): boolean {
    return this.aiBusyFields.has(key);
  }

  /**
   * A field the UI asked to bring into view (e.g. a chip in the guide's
   * "filled in" summary). The field's `AiFillReveal` scrolls to itself once it
   * is mounted — right away, or after the step it lives on has opened.
   */
  scrollRequest = $state<keyof Assistant | null>(null);

  requestScrollTo(key: keyof Assistant): void {
    this.scrollRequest = key;
  }

  /** Whether `key` was asked to scroll into view; claims the request, so it scrolls once. */
  claimScrollRequest(key: keyof Assistant): boolean {
    if (this.scrollRequest !== key) return false;
    this.scrollRequest = null;
    return true;
  }

  /** Whether `key`'s latest fill still needs its reveal; claims it, so it plays once. */
  claimAiFill(key: keyof Assistant): boolean {
    const fill = this.aiFills[key];
    if (fill === undefined || this.playedAiFills.get(key) === fill) return false;
    this.playedAiFills.set(key, fill);
    return true;
  }

  set<K extends keyof Assistant>(key: K, value: Assistant[K]): void {
    if (key === 'name') {
      this.setName(value as Assistant['name']);
      return;
    }
    if (key === 'handle') {
      this.handleEdited = true;
      this.handleChecking = false;
      this.handlePending = !!value;
    }
    this.draft = { ...this.draft, [key]: value };
    this.validator.clearError(key);
    this.setToSession();
    this.scheduleUpdate();
  }

  /**
   * Set a handle the guide picked. The server already made it unique, so it is
   * shown right away, and — unlike a typed one — it keeps following the name.
   */
  setGuideHandle(handle: Assistant['handle']): void {
    this.set('handle', handle);
    this.handleEdited = false;
  }

  /**
   * Set the name and, while the handle is still untouched, derive it from the
   * name. "Untouched" means empty or still the slug of the previous name
   * (see {@link handleFollowsName}) — so the handle follows the name until the
   * user edits it by hand, and picks the sync back up when they clear it.
   */
  private setName(name: Assistant['name']): void {
    const patch: Partial<Assistant> = { name };
    if (this.handleFollowsName()) {
      patch.handle = this.handleFromName(name);
      this.handleEdited = false;
      this.handleChecking = patch.handle !== '';
      this.handlePending = this.handleChecking;
      // One availability request for all suffix candidates, so the debounced
      // save usually carries a handle the server accepts instead of probing
      // it away one rejected PATCH at a time (the retry loop remains for races).
      if (patch.handle) void this.resolveDerivedHandle(patch.handle);
    }

    this.draft = { ...this.draft, ...patch };
    this.validator.clearError(...(Object.keys(patch) as (keyof Assistant)[]));
    this.setToSession();
    this.scheduleUpdate();
  }

  /**
   * Resolves a name-derived handle to the first free candidate: asks the
   * server once which of the candidates exist and adopts the first unknown
   * one. Superseded by a newer edit (or any network problem) without a
   * touch — the save cycle's own validation stays the authority.
   */
  private async resolveDerivedHandle(base: string): Promise<void> {
    const candidates = handleCandidates(base, this.MAX_HANDLE_SUFFIX);
    const existing = await fetchExistingHandles(candidates).catch(() => null);

    if (existing === null) return;
    if (this.handleEdited || this.draft.handle !== base) return;

    const free = firstFreeHandle(candidates, existing);
    if (free && free !== base) {
      // The pending debounced save reads the draft when it fires, so it
      // carries the resolved handle without re-arming the timer.
      this.draft = { ...this.draft, handle: free };
      this.setToSession();
    }
  }

  /** Slug within the server's handle rules (`[a-zA-Z0-9_-]`, max 255). */
  private handleFromName(name: string | null | undefined): string {
    return valueToSlug(name ?? '').slice(0, 255).replace(/-+$/, '');
  }

  /**
   * Whether the handle is still the one derived from the name: empty, or —
   * unless the user edited it directly — the name's slug, with or without the
   * `-2`, `-3`, ... suffix it got because the slug was taken (see
   * {@link patchWithSuffixedHandle}). Only drafts are derived: a released
   * assistant's handle is already addressed from chats and must not move
   * because of a rename.
   */
  private handleFollowsName(): boolean {
    if (this.draft.releaseStage !== ReleaseMode.DRAFT) {
      return false;
    }
    const handle = this.draft.handle ?? '';
    if (handle === '') {
      return true;
    }
    if (this.handleEdited) {
      return false;
    }
    const base = this.handleFromName(this.draft.name);
    return handle === base
      || (handle.startsWith(base) && /^-\d+$/.test(handle.slice(base.length)));
  }

  /**
   * Select a model and, when it actually changes, seed the tunable model
   * params (temperature, top-p) from that model's defaults. This is the one
   * place those values are initialized; afterwards the user can freely adjust
   * the sliders, which write straight to `modelTemp` / `modelTopP` via `set`.
   */
  setModel(modelId: string): void {
    if (modelId === this.draft.model) return;

    const model = this.aiModelStore.models.find((m) => m.model_id === modelId);
    const patch: Partial<Assistant> = { model: modelId };
    if (model) {
      // `parameters` is a free-form map keyed by the wire's parameter names
      // (`temperature` / `top_p`, not `temp` / `topP`) with `unknown` values —
      // see `wellKnownAiModelParameters` in ai-models.schema.ts. Only seed the
      // draft when the model actually declares a numeric default; otherwise
      // leave whatever the draft already had rather than clobbering it with
      // `undefined` (both fields are required, non-nullable numbers).
      const temperature = model.parameters?.temperature;
      const topP = model.parameters?.top_p;
      if (typeof temperature === 'number') patch.temp = temperature;
      if (typeof topP === 'number') patch.topP = topP;
      // A lower-output model can invalidate a maxTokens value chosen for a
      // bigger one — clamp it down so the draft never exceeds the model's
      // `limits.max_output_tokens` (the slider on the model page uses the same
      // limit as its upper bound). No default is seeded when the model doesn't
      // declare a limit; the existing value is left alone.
      const maxOutputTokens = getMaxOutputTokensLimit(model);
      if (maxOutputTokens !== null && this.draft.maxTokens > maxOutputTokens) {
        patch.maxTokens = maxOutputTokens;
      }
    }

    this.draft = { ...this.draft, ...patch };
    this.validator.clearError("model", "temp", "topP", "maxTokens");
    this.setToSession();
    this.scheduleUpdate();
  }

  private scheduleUpdate(): void {
    if (this.debounceTimer !== null) clearTimeout(this.debounceTimer);
    this.debounceTimer = setTimeout(() => {
      this.debounceTimer = null;
      this.updateServer();
    }, this.DEBOUNCE_MS);
  }

  /** Copy the given keys from draft into baseline, so they're no longer
   *  considered "changed". Done per request as it succeeds, so a later
   *  failure can't make an already-applied change (e.g. a prompt removal)
   *  get re-sent on the next save. */
  private commitKeys(keys: (keyof Assistant)[]): void {
    const patch: Partial<Assistant> = {};
    // `$state.snapshot` unwraps the reactive proxy into a plain value;
    // `structuredClone` (via `clone`) throws on the proxy.
    for (const key of keys)
      patch[key] = $state.snapshot(this.draft[key]) as any;
    this.baseline = { ...this.baseline, ...patch };
    // A successfully saved field can't still be in error.
    this.validator.clearError(...keys);
  }

  private async updateServer(): Promise<void> {
    // A discarded session saves nothing — a stray `saveAgain` re-run after
    // `discardDraft()` would otherwise PATCH (and 404 on) a deleted record.
    if (this.discarded) {
      return;
    }
    // Never let two save cycles overlap: they'd diff against the same
    // not-yet-committed baseline and send duplicate ops. Queue a re-run.
    if (this.saving) {
      this.saveAgain = true;
      return;
    }
    // `updateServer` only ever runs after `begin()` has installed a
    // server-issued draft, so a missing id here means it fired before that —
    // skip rather than send a request the backend can't route.
    if (!this.draft.id) {
      return;
    }
    this.saving = true;
    this.currentSave = this.runUpdateCycle();
    await this.currentSave;
  }

  /** One save cycle — only ever started by {@link updateServer}, which takes
   *  the `saving` lock and publishes the cycle as {@link currentSave} around
   *  it. */
  private async runUpdateCycle(): Promise<void> {
    const draftId = this.draft.id;
    if (!draftId) {
      this.saving = false;
      return;
    }

    // Tracks which single `Assistant` field the in-flight request is for, so
    // a validation error can be routed straight to that field's inline error.
    // Left `undefined` for the main assistant PATCH below, which can touch
    // several fields in one request — that one is routed by parsing the
    // JSON:API error pointer instead (see `reportSaveError`).
    let currentField: keyof Assistant | undefined;

    try {
      // Snapshot the changed keys;
      const changedKeys = new Set(this.changedKeys);

      if (this.isNewDraft) this.isNewDraft = false;

      // Split the changed keys to field updates and relationship groups.
      // Fields are updated on the assistant itself.
      // Relationships are grouped by "relationship assingment", "relationship update", "relationship creation"
      // The groups are:
      // - assistant settings (relationship update )
      // - starter prompts (relationship create/delete)
      // add/remove endpoint, everything else through `assistantToApi`.
      const assistantSettingKeys = ASSISTANT_SETTING_KEYS.filter((key) =>
        changedKeys.has(key),
      );
      for (const settingKey of assistantSettingKeys) {
        changedKeys.delete(settingKey);
        currentField = settingKey;
        await updateAssistantSetting(
          draftId,
          settingKey as "formality" | "language" | "answerStyle",
          this.draft[settingKey] as string,
        );
        this.commitKeys(assistantSettingKeys);
      }

      if (changedKeys.has("starterPrompts")) {
        changedKeys.delete("starterPrompts");
        currentField = "starterPrompts";

        const before = this.baseline.starterPrompts ?? [];
        const after = this.draft.starterPrompts ?? [];
        const added = after.filter((p) => !before.includes(p));
        const removed = before.filter((p) => !after.includes(p));

        if (added.length) {
          await createAssistantPrompts(draftId, added);
        }
        if (removed.length) {
          await removeAssistantPrompts(draftId, removed);
        }
        this.commitKeys(["starterPrompts"]);
      }

      if(changedKeys.has("avatar")){
        changedKeys.delete("avatar");
        currentField = "avatar";
        if(this.draft.avatar){
          const avatar = await createOrUpdateAssistantAvatar(
              draftId,
              avatarToApi(this.draft, this.draft.avatar))
          this.draft.avatar.id = avatar.id;
          this.commitKeys(["avatar"]);
        }
      }

      // The release note never rides the autosave PATCH — it is sent by the
      // release action (see `requestRelease`). Dropping it here keeps a
      // note-only edit from firing an empty PATCH, while `isDirty` (which
      // reads the unfiltered `changedKeys`) still flags it as unsent.
      changedKeys.delete("submissionNote");

      if (changedKeys.size) {
        currentField = undefined;
        // Both effective sets below judge against the AI catalogs: make sure
        // they are loaded (a no-op unless a load failed or a refresh is in flight).
        await ensureAiCatalogsLoaded(this.app, this.aiModelStore, this.aiToolStore);
        // Send only the tools the selected model can fulfil, and force the
        // relationship into the payload whenever that effective set drifted
        // from what the server holds (model switch, or an unsupported tool
        // was toggled on) — the draft keeps the full selection.
        const effectiveAiTools = this.effectiveAiTools();
        const effectiveAiToolIds = (effectiveAiTools ?? []).map(t => t.id).sort();
        if (!valuesEqual(effectiveAiToolIds, this.lastSyncedAiToolIds)) {
          changedKeys.add('aiTools');
        }
        // The capability selections follow the same rule.
        const effectiveCapabilities = this.effectiveCapabilities();
        if (effectiveCapabilities !== null && !valuesEqual(effectiveCapabilities, this.lastSyncedCapabilities)) {
          changedKeys.add('capabilities');
        }
        await this.patchAssistant(
          draftId,
          changedKeys,
          effectiveAiTools,
          effectiveCapabilities ?? this.draft.capabilities ?? [],
        );
        this.lastSyncedAiToolIds = effectiveAiToolIds;
        this.lastSyncedCapabilities = effectiveCapabilities ?? this.lastSyncedCapabilities;
        this.commitKeys([...changedKeys]);
      }

    } catch (err) {
      // Surface the error without losing the dirty state so the user can retry.
      this.reportSaveError(err, currentField);
    } finally {
      this.saving = false;
      // Settled either way — unless a newer edit is still waiting to be sent.
      if (!this.saveAgain && this.debounceTimer === null) {
        this.handlePending = false;
        if (this.handleChecking) {
          this.handleChecking = false;
          // Same reveal as a field the guide filled in (`AiFillReveal`).
          this.markAiFilled(['handle']);
        }
      }
      // Flush any change that arrived while this cycle was in flight.
      if (this.saveAgain) {
        this.saveAgain = false;
        void this.updateServer();
      }
    }
  }

  /**
   * The main assistant PATCH. A rejected handle must not take the rest of the
   * request down with it — the server validates the whole body, so one taken
   * handle would otherwise leave name, description etc. unsaved too.
   *
   * A taken handle that was derived from the name is retried with a suffix
   * (see {@link patchWithSuffixedHandle}). Any other rejected handle gets its
   * inline error and is dropped from `changedKeys`, so it stays unsaved (and
   * dirty) while the remaining fields are saved without it. The error keeps
   * the General step from being left (see
   * `BuilderValidatorContext.firstIncompleteStep`) until the user picks a
   * handle the server accepts.
   */
  private async patchAssistant(
    draftId: string,
    changedKeys: Set<keyof Assistant>,
    aiTools: Assistant['aiTools'],
    capabilities: string[],
  ): Promise<void> {
    // Already rejected and not edited since: don't re-send it with every save.
    if (this.validator.errorFor('handle')) {
      changedKeys.delete('handle');
    }
    if (!changedKeys.size) {
      return;
    }

    const body = () => assistantToApi({...this.draft, aiTools, capabilities}, changedKeys);
    try {
      await updateAssistant(draftId, body());
    } catch (err) {
      const apiErr = ApiError.from(err);
      const handleRejected = apiErr.isValidation
        && apiErr.fieldErrors.some(fieldError => fieldError.field === 'handle');
      if (!changedKeys.has('handle') || !handleRejected) {
        throw err;
      }

      if (await this.patchWithSuffixedHandle(draftId, changedKeys, aiTools, capabilities)) {
        return;
      }

      this.validator.recordServerErrors(err);
      // The server's message is untranslated. A handle within its format
      // rules (see `AssistantRequest`) can only have failed on uniqueness.
      if (/^[a-zA-Z0-9_-]{1,255}$/.test(this.draft.handle ?? '')) {
        this.validator.recordFieldError('handle', this.translate('assistants.builder.general.handle_taken'));
      }

      changedKeys.delete('handle');
      if (changedKeys.size) {
        await updateAssistant(draftId, body());
      }
    }
  }

  /**
   * Re-sends the assistant PATCH with `-2`, `-3`, ... appended to a handle the
   * server rejected as taken — the same scheme the builder guide uses
   * (`AssistantBuilderGuideService::uniqueHandle`). Only a handle derived from
   * the name is suffixed; one the user typed is theirs to change, so it keeps
   * its inline error instead.
   *
   * Returns whether the PATCH went through. The free handle is only written
   * to the draft once the server accepted it, so the input doesn't cycle
   * through the taken candidates.
   */
  private async patchWithSuffixedHandle(
    draftId: string,
    changedKeys: Set<keyof Assistant>,
    aiTools: Assistant['aiTools'],
    capabilities: string[],
  ): Promise<boolean> {
    const taken = this.draft.handle ?? '';
    const base = this.handleFromName(this.draft.name);
    if (base === '' || taken === '' || !this.handleFollowsName()) {
      return false;
    }

    for (let suffix = 2; suffix <= this.MAX_HANDLE_SUFFIX; suffix++) {
      // Renamed or edited by hand while a candidate was in flight: that newer
      // handle is saved (and judged) by the queued re-run.
      if (this.draft.handle !== taken) {
        changedKeys.delete('handle');
        if (changedKeys.size) {
          await updateAssistant(draftId, assistantToApi({...this.draft, aiTools, capabilities}, changedKeys));
        }
        return true;
      }
      const handle = `${base.slice(0, 255 - `-${suffix}`.length)}-${suffix}`;
      if (handle === taken) {
        continue;
      }
      try {
        await updateAssistant(draftId, assistantToApi({...this.draft, aiTools, capabilities, handle}, changedKeys));
      } catch (err) {
        const apiErr = ApiError.from(err);
        if (apiErr.isValidation && apiErr.fieldErrors.some(fieldError => fieldError.field === 'handle')) {
          continue;
        }
        throw err;
      }

      if (this.draft.handle === taken) {
        this.draft = {...this.draft, handle};
        this.setToSession();
      } else {
        // Keep the newer handle dirty for the queued re-run.
        changedKeys.delete('handle');
      }
      return true;
    }

    return false;
  }

  /**
   * Routes a failed autosave to where the user will actually see it.
   *
   * - Connection/server errors (not validation) always go to a toast — the
   *   save runs in the background with no other UI signal, and there's no
   *   single field to blame.
   * - A validation error on a sub-resource request (settings/prompts/avatar)
   *   is routed straight to the known `fieldKey` — those requests' own
   *   attribute names (`value`, `text`, `icon_css`, ...) belong to a
   *   different JSON:API resource than `assistants` and would never match
   *   `apiFieldToAssistantKey`'s pointer-based lookup.
   * - A validation error on the main assistant PATCH (`fieldKey` undefined,
   *   since it can touch several fields at once) is routed by parsing the
   *   error pointer via `recordServerErrors`. If that can't match any known
   *   field — an unmapped or unexpected pointer — it falls back to a toast
   *   rather than failing silently.
   */
  private reportSaveError(err: unknown, fieldKey?: keyof Assistant): void {
    // A discarded session ignores its own dying saves — the record is gone
    // by design (see `discardDraft`), that's not an error worth surfacing.
    if (this.discarded) {
      return;
    }
    const apiErr = ApiError.from(err);
    this.error = apiErr.message;
    console.error("Failed to save assistant:", apiErr);

    if (!apiErr.isValidation) {
      this.toast.error(`Could not save your changes. ${apiErr.userMessage}`);
      return;
    }

    if (fieldKey) {
      this.validator.recordFieldError(fieldKey, apiErr.fieldErrors[0]?.message ?? apiErr.userMessage);
      return;
    }

    if (!this.validator.recordServerErrors(err)) {
      this.toast.error(`Could not save your changes. ${apiErr.userMessage}`);
    }
  }

  /** Releases the draft at its chosen stage; resolves whether it went through. */
  async requestRelease(): Promise<boolean> {
    try {
      // Land any edit still pending in the debounce pipeline first, so the
      // release (and its note) describes what is actually on the server.
      await this.flushSave();
      if (!(await requestAssistantRelease(this.draft))) {
        this.toast.error(this.translate("assistants.builder.publish.save_failed"));
        return false;
      }
      // Fetch the servers review state for the assistant.
      let review: Review | null;
      try {
        review = await getAssistantReview(this.draft.id);
      } catch {
        review = this.draft.releaseStage === ReleaseMode.ORGANIZATIONAL
          || this.draft.releaseStage === ReleaseMode.FEDERATED
          ? { status: ReviewStage.PENDING, reason: null, reviewedAt: null }
          : null;
      }
      this.draft = {
        ...this.draft,
        requested_release_stage: this.draft.releaseStage,
        submissionNote: '', // Resets note for next publish
        review,
      };
      // The publish is this session's new starting point: snapshot it so
      // `hasSessionChanges` stops reporting the release itself as an edit.
      this.sessionOrigin = clone(this.draft);
      this.commitKeys(['submissionNote']);
      this.committed = true;
      this.setToSession();
      // Draft and private are applied right away; the other stages go through
      // the admin review.
      this.toast.success(
        this.draft.releaseStage === ReleaseMode.DRAFT || this.draft.releaseStage === ReleaseMode.PRIVATE
          ? this.translate("assistants.builder.publish.saved")
          : this.translate("assistants.builder.publish.submitted"),
      );
      return true;
    } catch (err) {
      const apiErr = ApiError.from(err);
      this.toast.error(`${this.translate("assistants.builder.publish.save_failed")} ${apiErr.userMessage}`);
      return false;
    }
  }


  /**
   * Saves immediately, cancelling any pending debounced autosave. Used when
   * the user chooses to keep the draft on exit: the server record (and the
   * "Entwürfe" list built on it) must reflect the latest edits before the
   * builder is left.
   *
   * Never rejects: a failed save is reported by the pipeline itself (toast /
   * inline field error) with the dirty state kept — callers that need to know
   * whether everything landed check {@link isDirty} afterwards.
   */
  async flushSave(): Promise<void> {
    if (this.debounceTimer !== null) {
      clearTimeout(this.debounceTimer);
      this.debounceTimer = null;
    }
    // Wait out any cycle still in flight first: entering `updateServer` now
    // would just queue `saveAgain` and return before the flush happened. A
    // cycle re-runs itself while changes arrived mid-save, so looping until
    // `saving` clears drains the whole pipeline; the final `updateServer`
    // below then covers whatever changed after the last snapshot.
    while (this.saving) {
      await this.currentSave;
    }
    await this.updateServer();
  }

  /**
   * Permanently discards the draft: deletes the server-side record and the
   * session copy. Marks the session discarded *before* deleting so an
   * autosave still in flight failing against the deleted record is muted
   * rather than toasted as a save error.
   *
   * Rejects when the server delete fails — callers should keep the user in
   * the builder then, since the draft still exists.
   */
  async discardDraft(): Promise<void> {
    if (this.debounceTimer !== null) {
      clearTimeout(this.debounceTimer);
      this.debounceTimer = null;
    }
    this.discarded = true;
    this.removeStoredData();
    const draftId = this.draft.id;
    if (draftId) {
      await deleteAssistant(draftId);
    }
  }

  readonly isDirty = $derived(this.changedKeys.size > 0);

  /** Whether the handle in the input is one the server accepted as free:
   *  saved as it stands, with no check pending and no error on it. */
  get handleAvailable(): boolean {
    return !!this.draft.handle
      && this.draft.handle === this.baseline.handle
      && !this.handlePending
      && !this.validator.errorFor('handle');
  }
  STORAGE_KEY = "assistant_draft";
  private setToSession(): void {
    try {
      sessionStorage.setItem(
        this.STORAGE_KEY,
        JSON.stringify({
          draft: this.draft,
          baseline: this.baseline,
          sessionOrigin: this.sessionOrigin,
          mode: this.mode,
        }),
      );
    } catch {
      console.error("Failed to set assistant in session");
    }
  }

  restoreFromSession(): boolean {
    try {
      const raw = sessionStorage.getItem(this.STORAGE_KEY);
      if (!raw) return false;
      const { draft, baseline, sessionOrigin, mode } = JSON.parse(raw) as {
        draft: Assistant;
        baseline: Assistant;
        sessionOrigin?: Assistant;
        mode: BuilderMode;
      };
      this.draft = draft;
      this.baseline = baseline;
      // Sessions stored before the snapshot existed fall back to the last
      // saved state — the closest thing to an origin still on record.
      this.sessionOrigin = sessionOrigin ?? clone(baseline);
      this.mode = mode;
      this.validator.init(baseline);
      return true;
    } catch {
      console.error("Failed to retrieve assistant in session");
      return false;
    }
  }

  /**
   * Refreshes the server-truth review state onto a restored draft.
   *
   * A restored session resumes from the sessionStorage snapshot, review
   * state included — which may be stale: an admin can approve, deny or flag
   * the assistant while the session sits in storage, and the publish page's
   * status card would keep showing the snapshot's verdict. `review` is an
   * identity key (see `IDENTITY_KEYS`), so writing it neither dirties the
   * draft nor touches change-tracking; the refreshed state is persisted
   * back into the snapshot.
   *
   * Best-effort by design: a failed fetch keeps the snapshot's state rather
   * than breaking `init()`, and a session discarded while the request was
   * in flight is left alone.
   */
  private async refreshReviewState(): Promise<void> {
    try {
      const review = await getAssistantReview(this.draft.id);
      if (this.discarded) {
        return;
      }
      this.draft = { ...this.draft, review };
      this.setToSession();
    } catch {
      // Keep the snapshot's review state.
    }
  }

  private removeStoredData() {
    sessionStorage.removeItem(this.STORAGE_KEY);
  }

  // Register once when the store is initialized
  private registerUnloadCleanup(): void {
    window.addEventListener("visibilitychange", () => {
      if (
        document.visibilityState === "hidden" &&
        this.isNewDraft &&
        !this.isDirty
      ) {
        const url = `/api/assistants/${this.draft.id}`;
        // sendBeacon survives tab close; fetch() does not
        navigator.sendBeacon(url, JSON.stringify({ _method: "DELETE" }));
      }
    });
  }
}

// HMR-safe: a hot-reloaded builder module keeps talking to the mounted layout's session.
const [get, set] = createStableContext<BuilderContext>('hawki.assistants.builder');

/** Returns the builder session published by the nearest {@link createBuilderContext} ancestor. */
export function useBuilderContext(): BuilderContext {
  const context: BuilderContext | null | undefined = get();
  if (!context) {
    throw new Error('No BuilderContext found in the Svelte context tree. Call createBuilderContext() in a parent component.');
  }
  return context;
}

/**
 * Creates a builder session and publishes it to the component subtree. Call
 * once, in the component that owns the build/edit flow (the `/advance/*`
 * layout); the instance dies with that component.
 *
 * Does **not** fetch/restore — call `.init()` when ready, so the owner
 * decides the timing (mirrors `AssistantListContext.load()`).
 */
export function createBuilderContext(
  toast: ToastContext,
  translate: (key: string) => string,
): BuilderContext {
  const context = new BuilderContext(toast, translate);
  set(context);
  return context;
}
