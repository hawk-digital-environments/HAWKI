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
import { ReleaseMode } from "$plugins/assistants/types/assistant/ReleaseMode";
import { ReviewStage } from "$plugins/assistants/types/assistant/ReviewStage";
import { publishStateOf, type PublishState } from "./builderReleaseState.js";
import {
  assistantIdentityToApi,
  assistantToApi,
  createEmptyAssistant,
  ASSISTANT_SETTING_KEYS
} from "$plugins/assistants/api/schemas/resources/assistants.schema";
import {avatarToApi} from "$plugins/assistants/api/schemas/resources/assistant-avatars.schema"
import {
  createAssistant,
  updateAssistant,
  updateAssistantVersion,
  deleteAssistant,
  discardDraft as deleteDraftRow,
  createDraft,
  requestAssistantRelease,
  abortRelease as requestReleaseAbort,
  cancelReview,
  listSubmissionBlocks,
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
   * session's lifetime: it is what {@link hasSessionChanges} compares against
   * to decide whether leaving is worth asking about at all.
   */
  sessionOrigin = $state<Assistant>(createEmptyAssistant());

  mode = $state<BuilderMode>("create");

  /** True while `startNew()` is waiting on the server to mint the record. */
  loading = $state(false);
  error = $state<string | null>(null);

  /** True while the session start creates the draft row an identity lacks. */
  draftCreating = $state(false);

  /**
   * The active submission block on the signed-in user, read from
   * `assistant-submission-blocks` at session start: they may still edit, but
   * neither create assistants nor submit releases. `null` when unblocked or
   * not yet known.
   */
  submissionBlock = $state<{ reason: string } | null>(null);

  /**
   * The content row this session edits. An assistant is an identity whose
   * content lives in rows (`types/assistant/Version.ts`); the builder always
   * edits the `draft` row, so every content write is addressed by this id —
   * `null` only before the first draft exists, or after it was discarded.
   */
  get draftRowId(): string | null {
    return this.draft.draft?.id ?? null;
  }

  /**
   * The draft is read-only: a review is pending on it, or a release is being
   * prepared from it. Derived server-side (`draft_locked`); the layout makes
   * the content area inert and every save is skipped while it holds.
   */
  readonly draftLocked = $derived(this.draft.draftLocked);
  /** Why the draft is locked: a pending review, or a release prepared from it. */
  readonly lockReason = $derived(this.draft.lockReason);

  /** The identity has a live release — its draft is "changes next to a released version". */
  readonly hasLiveRelease = $derived(this.draft.release !== null);

  /**
   * The server holds a handle, and a handle is write-once (first set wins):
   * the field is read-only from here on. `baseline` is the last *saved*
   * state, and the handle only ever reaches it through a successful write.
   */
  readonly handleFinal = $derived(this.baseline.handle !== null && this.baseline.handle !== '');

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
  /** True while a handle commit is on its way to the server; the handle
   *  input shows a spinner until the verdict is in (see `commitHandle`). */
  handlePending = $state(false);
  /** The handle commit in flight, if any — commit points await it instead of racing it. */
  private handleCommit: Promise<void> | null = null;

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
        this.toast.error(`${this.translate('assistants.builder.toast.open_failed')} ${apiErr.userMessage}`);
        // Fall through to the normal restore-or-create path below.
      }
    }

    void this.loadSubmissionBlock();

    if (this.restoreFromSession()) {
      // Refresh the server-owned state (rows, lock, reviews)
      if (this.draft.id) {
        void this.refreshServerState();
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
      this.toast.error(`${this.translate('assistants.builder.toast.create_failed')} ${apiErr.userMessage}`);
    } finally {
      this.loading = false;
      if (this.error) {
        throw Error(this.error);
      }
    }
  }

  /**
   * Open one of the user's own assistants for editing. Refetches the identity
   * with {@link ASSISTANT_EDIT_INCLUDES} — the privileged relationships the
   * owner-only edit path may load (the draft row with its knowledge files,
   * prompts, setting values and attached `ai_tools`, plus the other rows and
   * the review history). The public detail page intentionally omits the
   * privileged ones to avoid a 403 for non-creators. Mirrors the
   * fetch-then-begin shape of {@see remix} and {@see startNew}.
   *
   * A released assistant need not have a draft row — it is created here, so
   * the builder never opens on something it cannot save.
   */
  async edit(id: string): Promise<void> {
    const detailed = await getAssistant(id, {
      include: [...ASSISTANT_EDIT_INCLUDES],
    });
    this.begin(detailed, "edit");
    if (!this.draftRowId) {
      await this.createDraftFromRelease();
    }
  }

  /**
   * Creates the draft row an identity lacks: cloned from its live release,
   * or empty when nothing is released. Resolves whether the session can edit
   * afterwards; a failure is reported and leaves the `no draft yet` state,
   * whose button calls this again.
   */
  async createDraftFromRelease(): Promise<boolean> {
    const id = this.draft.id;
    if (!id || this.draftRowId) return false;

    this.draftCreating = true;
    try {
      await createDraft(id);
      this.begin(await getAssistant(id, { include: [...ASSISTANT_EDIT_INCLUDES] }), this.mode);
      return true;
    } catch (err) {
      const apiErr = ApiError.from(err);
      this.toast.error(`${this.translate('assistants.builder.state.no_draft_failed')} ${apiErr.userMessage}`);
      return false;
    } finally {
      this.draftCreating = false;
    }
  }

  /** The publish step's status: the rows' state, with the user's submission block on top. */
  readonly releaseStatus = $derived<PublishState>(
    this.submissionBlock ? 'blocked' : publishStateOf(this.draft)
  );

  /**
   * Whether this session edits a draft that sits next to a live release —
   * the state whose exit is always a decision (decline / request review /
   * keep as private), never silent. A locked draft is not decidable, so it
   * does not count.
   */
  readonly hasDecidableChanges = $derived(this.hasLiveRelease && this.draftRowId !== null && !this.draftLocked);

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
   * possibly published — which is never deleted on the way out; what can be
   * discarded there is its draft row ({@link discardChanges}).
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
    // A locked draft is read-only (see `draftLocked`); the layout already
    // makes the content inert, this keeps programmatic writers honest too.
    if (this.draftLocked) return;
    if (key === 'name') {
      this.setName(value as Assistant['name']);
      return;
    }
    if (key === 'handle') {
      // Write-once: once the server holds a handle, no edit can land.
      if (this.handleFinal) return;
      this.handleEdited = true;
      this.handleChecking = false;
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
   * Commit the handle the user just picked by leaving its field: the one
   * interaction besides the session's commit points (leaving the step,
   * releasing, keeping on exit) that writes it — see {@link commitHandle}.
   */
  commitHandleOnBlur(): void {
    if (this.handleUnsaved) void this.commitHandle();
  }

  /** A handle is picked locally but not on the server yet. */
  readonly handleUnsaved = $derived(
    !this.handleFinal && !valuesEqual(this.draft.handle ?? null, this.baseline.handle)
  );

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
      // One availability request for all suffix candidates, so the handle
      // shown is usually one the server accepts when it is committed (the
      // retry loop in `writeHandle` remains for races).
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
   * one. A pure availability probe — nothing is written (see
   * {@link commitHandle}). Superseded by a newer edit (or any network
   * problem) without a touch.
   */
  private async resolveDerivedHandle(base: string): Promise<void> {
    const candidates = handleCandidates(base, this.MAX_HANDLE_SUFFIX);
    const existing = await fetchExistingHandles(candidates).catch(() => null);

    if (existing !== null && !this.handleEdited && this.draft.handle === base) {
      const free = firstFreeHandle(candidates, existing);
      if (free && free !== base) {
        this.draft = { ...this.draft, handle: free };
        this.setToSession();
      }
    }

    // The resolved handle is revealed like a field the guide filled in.
    if (this.handleChecking) {
      this.handleChecking = false;
      this.markAiFilled(['handle']);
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
   * {@link writeHandle}). Never once the server holds a handle: it is
   * write-once then and must not move because of a rename.
   */
  private handleFollowsName(): boolean {
    if (this.handleFinal) {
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
    // A locked draft is read-only server-side; the PATCH would answer 422.
    if (this.draftLocked) {
      return;
    }
    // Never let two save cycles overlap: they'd diff against the same
    // not-yet-committed baseline and send duplicate ops. Queue a re-run.
    if (this.saving) {
      this.saveAgain = true;
      return;
    }
    // `updateServer` only ever runs after `begin()` has installed a
    // server-issued draft row, so a missing id here means it fired before
    // that — skip rather than send a request the backend can't route.
    if (!this.draftRowId) {
      return;
    }
    this.saving = true;
    this.currentSave = this.runUpdateCycle();
    await this.currentSave;
  }

  /** One save cycle — only ever started by {@link updateServer}, which takes
   *  the `saving` lock and publishes the cycle as {@link currentSave} around
   *  it. Everything here addresses the draft **row**; the identity's one
   *  writable attribute, the handle, has its own path ({@link commitHandle}). */
  private async runUpdateCycle(): Promise<void> {
    const draftRowId = this.draftRowId;
    if (!draftRowId) {
      this.saving = false;
      return;
    }

    // Tracks which single `Assistant` field the in-flight request is for, so
    // a validation error can be routed straight to that field's inline error.
    // Left `undefined` for the content-row PATCH below, which can touch
    // several fields in one request — that one is routed by parsing the
    // JSON:API error pointer instead (see `reportSaveError`).
    let currentField: keyof Assistant | undefined;

    try {
      // Snapshot the changed keys;
      const changedKeys = new Set(this.changedKeys);

      if (this.isNewDraft) this.isNewDraft = false;

      // Split the changed keys to field updates and relationship groups.
      // Fields are updated on the draft row itself.
      // Relationships are grouped by "relationship assingment", "relationship update", "relationship creation"
      // The groups are:
      // - assistant settings (relationship update )
      // - starter prompts (relationship create/delete)
      // - the avatar (its own resource)
      // Everything else goes through `assistantToApi`.
      const assistantSettingKeys = ASSISTANT_SETTING_KEYS.filter((key) =>
        changedKeys.has(key),
      );
      for (const settingKey of assistantSettingKeys) {
        changedKeys.delete(settingKey);
        currentField = settingKey;
        await updateAssistantSetting(
          draftRowId,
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
          await createAssistantPrompts(draftRowId, added);
        }
        if (removed.length) {
          await removeAssistantPrompts(draftRowId, removed);
        }
        this.commitKeys(["starterPrompts"]);
      }

      if(changedKeys.has("avatar")){
        changedKeys.delete("avatar");
        currentField = "avatar";
        if(this.draft.avatar){
          const avatar = await createOrUpdateAssistantAvatar(
              draftRowId,
              avatarToApi(draftRowId, this.draft.avatar))
          this.draft.avatar.id = avatar.id;
          this.commitKeys(["avatar"]);
        }
      }

      // The handle is the identity's attribute and write-once: it never
      // rides the debounced autosave, only its explicit commit.
      changedKeys.delete("handle");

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
        if (changedKeys.size) {
          await updateAssistantVersion(draftRowId, assistantToApi(
            {...this.draft, aiTools: effectiveAiTools, capabilities: effectiveCapabilities ?? this.draft.capabilities ?? []},
            changedKeys,
          ));
          this.lastSyncedAiToolIds = effectiveAiToolIds;
          this.lastSyncedCapabilities = effectiveCapabilities ?? this.lastSyncedCapabilities;
          this.commitKeys([...changedKeys]);
        }
      }

    } catch (err) {
      // Surface the error without losing the dirty state so the user can retry.
      this.reportSaveError(err, currentField);
    } finally {
      this.saving = false;
      // Flush any change that arrived while this cycle was in flight.
      if (this.saveAgain) {
        this.saveAgain = false;
        void this.updateServer();
      }
    }
  }

  /**
   * Writes the handle to the identity — the one moment it can change.
   *
   * A handle is write-once (the server rejects any change to a set one), so
   * it is committed at the points where the user stands by it — leaving its
   * field ({@link commitHandleOnBlur}), leaving the General step, releasing,
   * keeping the draft on exit ({@link flushSave}) — and never by the
   * debounced autosave: a name-derived suggestion would otherwise be frozen
   * to the first slug the name produced.
   *
   * A taken handle derived from the name is retried with a suffix
   * ({@link writeHandle}). Any other rejected handle gets its inline error
   * and stays unsaved (and dirty) until the user picks one the server
   * accepts; the content saves are separate requests and never blocked by it.
   */
  async commitHandle(): Promise<void> {
    // One commit at a time: a second commit point awaits the first instead
    // of racing it, then re-judges against the state it left behind.
    while (this.handleCommit) {
      await this.handleCommit;
    }
    if (this.handleFinal || this.draftLocked || !this.draft.id) return;

    const handle = this.draft.handle ?? '';
    // Nothing picked yet, or already rejected and not edited since: don't
    // re-send it at every commit point.
    if (handle === '' || this.validator.errorFor('handle')) return;

    const commit = this.runHandleCommit(handle);
    this.handleCommit = commit;
    try {
      await commit;
    } finally {
      if (this.handleCommit === commit) this.handleCommit = null;
    }
  }

  private async runHandleCommit(handle: string): Promise<void> {
    this.handlePending = true;
    let landed = false;
    try {
      landed = await this.writeHandle(handle);
    } catch (err) {
      this.reportSaveError(err, 'handle');
    } finally {
      this.handlePending = false;
    }
    if (landed) {
      this.commitKeys(['handle']);
      // Same reveal as a field the guide filled in (`AiFillReveal`).
      if (this.handleChecking) {
        this.handleChecking = false;
        this.markAiFilled(['handle']);
      }
    }
  }

  /**
   * One attempt to write `handle`. A taken name-derived handle is re-sent
   * with `-2`, `-3`, ... appended — the same scheme the builder guide uses
   * (`AssistantBuilderGuideService::uniqueHandle`); one the user typed is
   * theirs to change, so it is rejected as it stands.
   *
   * Resolves whether the write went through. A free handle is only written
   * to the draft once the server accepted it, so the input doesn't cycle
   * through the taken candidates.
   */
  private async writeHandle(handle: string): Promise<boolean> {
    const identityId = this.draft.id!;
    const write = (value: string) =>
      updateAssistant(identityId, assistantIdentityToApi({ ...this.draft, id: identityId, handle: value }));

    try {
      await write(handle);
    } catch (err) {
      const rejected = (error: unknown) => {
        const apiErr = ApiError.from(error);
        return apiErr.isValidation && apiErr.fieldErrors.some(fieldError => fieldError.field === 'handle');
      };
      if (!rejected(err)) {
        throw err;
      }

      const base = this.handleFromName(this.draft.name);
      if (!this.handleEdited && base !== '' && this.handleFollowsName()) {
        for (let suffix = 2; suffix <= this.MAX_HANDLE_SUFFIX; suffix++) {
          // Renamed or edited by hand while a candidate was in flight: that
          // newer handle is the one to judge.
          if (this.draft.handle !== handle) {
            return this.writeHandle(this.draft.handle ?? '');
          }
          const candidate = `${base.slice(0, 255 - `-${suffix}`.length)}-${suffix}`;
          if (candidate === handle) {
            continue;
          }
          try {
            await write(candidate);
          } catch (candidateErr) {
            if (rejected(candidateErr)) {
              continue;
            }
            throw candidateErr;
          }

          if (this.draft.handle === handle) {
            this.draft = {...this.draft, handle: candidate};
            this.setToSession();
          }
          // Otherwise the newer handle stays dirty for the next commit point.
          return true;
        }
      }

      // Typed by the user, or every candidate taken: rejected as it stands.
      this.validator.recordServerErrors(err);
      // The server's message is untranslated. A handle within its format
      // rules (see `AssistantRequest`) can only have failed on uniqueness.
      if (/^[a-zA-Z0-9_-]{1,255}$/.test(handle)) {
        this.validator.recordFieldError('handle', this.translate('assistants.builder.general.handle_taken'));
      }
      throw err;
    }

    return true;
  }

  /**
   * Routes a failed save to where the user will actually see it.
   *
   * - Connection/server errors (not validation) always go to a toast — the
   *   save runs in the background with no other UI signal, and there's no
   *   single field to blame.
   * - A validation error on a sub-resource request (settings/prompts/avatar)
   *   is routed straight to the known `fieldKey` — those requests' own
   *   attribute names (`value`, `text`, `icon_css`, ...) belong to a
   *   different JSON:API resource and would never match
   *   `apiFieldToAssistantKey`'s pointer-based lookup.
   * - A validation error on the content-row PATCH (`fieldKey` undefined,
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
      this.toast.error(`${this.translate('assistants.builder.toast.save_failed')} ${apiErr.userMessage}`);
      return;
    }

    if (fieldKey === 'handle') {
      // `writeHandle` already recorded the translated verdict.
      return;
    }

    if (fieldKey) {
      this.validator.recordFieldError(fieldKey, apiErr.fieldErrors[0]?.message ?? apiErr.userMessage);
      return;
    }

    if (!this.validator.recordServerErrors(err)) {
      this.toast.error(`${this.translate('assistants.builder.toast.save_failed')} ${apiErr.userMessage}`);
    }
  }

  /**
   * Submits the draft for release at `stage`. A public target opens a review
   * and locks the draft; a private one starts the release pipeline. Either
   * way the live release is untouched — the new content goes live through
   * the pipeline's swap — and the action's response is the identity as the
   * server holds it afterwards, taken over wholesale (the draft is locked
   * now, the new review is in the history, a private release shows as the
   * prepared release).
   *
   * Resolves whether it went through. Pending edits are landed first, so the
   * release describes what is actually on the server; anything that could
   * not be saved stops the release instead of submitting stale content.
   */
  async requestRelease(stage: ReleaseMode, note?: string | null): Promise<boolean> {
    const id = this.draft.id;
    if (!id) return false;
    try {
      await this.flushSave();
      if (this.isDirty) {
        this.toast.error(this.translate("assistants.builder.publish.save_failed"));
        return false;
      }
      this.applyServerState(await requestAssistantRelease(id, stage, note));
      this.committed = true;
      this.toast.success(
        stage === ReleaseMode.PRIVATE
          ? this.translate("assistants.builder.publish.release_started")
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
   * Stops the author's own **private** release while it is still being
   * prepared: the prepared row is deleted and the draft is editable again.
   * Resolves whether it went through.
   */
  async abortRelease(): Promise<boolean> {
    const id = this.draft.id;
    if (!id || !this.draft.pendingRelease) return false;
    try {
      await requestReleaseAbort(id);
      this.applyServerState(await getAssistant(id, { include: [...ASSISTANT_EDIT_INCLUDES] }));
      this.committed = false;
      this.toast.success(this.translate("assistants.builder.publish.release_aborted"));
      return true;
    } catch (err) {
      const apiErr = ApiError.from(err);
      this.toast.error(`${this.translate("assistants.builder.publish.save_failed")} ${apiErr.userMessage}`);
      return false;
    }
  }

  /**
   * Withdraws a submission no reviewer has picked up yet (`open`): the
   * review is closed as withdrawn and the draft unlocks. Resolves whether it
   * went through.
   */
  async cancelSubmission(): Promise<boolean> {
    const review = this.draft.review;
    if (!this.draft.id || review?.status !== ReviewStage.OPEN) return false;
    try {
      await cancelReview(review.id);
      this.applyServerState(await getAssistant(this.draft.id, { include: [...ASSISTANT_EDIT_INCLUDES] }));
      this.committed = false;
      this.toast.success(this.translate("assistants.builder.publish.canceled"));
      return true;
    } catch (err) {
      const apiErr = ApiError.from(err);
      this.toast.error(`${this.translate("assistants.builder.publish.save_failed")} ${apiErr.userMessage}`);
      return false;
    }
  }

  /**
   * Saves immediately, cancelling any pending debounced autosave. Used when
   * the user stands by the current state: keeping the draft on exit, leaving
   * a step, releasing, starting a test chat — the server record (and the
   * lists built on it) must reflect the latest edits first. It also commits
   * a picked-but-unsaved handle (see {@link commitHandle}).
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
    await this.commitHandle();
  }

  /**
   * Permanently discards the assistant: deletes the server-side identity
   * with every content row, and the session copy. Marks the session
   * discarded *before* deleting so an autosave still in flight failing
   * against the deleted record is muted rather than toasted as a save error.
   *
   * Rejects when the server delete fails — callers should keep the user in
   * the builder then, since the assistant still exists.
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

  /**
   * Declines the changes of a draft that sits next to a live release: the
   * draft row is deleted, the released version stays exactly as it is. The
   * counterpart of `discardDraft` for assistants that have something to lose.
   *
   * Rejects when the server delete fails — the draft still exists then, so
   * the user must not be navigated away believing it was dealt with.
   */
  async discardChanges(): Promise<void> {
    if (this.debounceTimer !== null) {
      clearTimeout(this.debounceTimer);
      this.debounceTimer = null;
    }
    const draftRowId = this.draftRowId;
    if (!draftRowId) return;
    this.discarded = true;
    this.removeStoredData();
    await deleteDraftRow(draftRowId);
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
      // A snapshot from before the row split has no draft row to save to.
      if (draft.draft === undefined || baseline.draft === undefined) return false;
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
   * Refreshes the server-owned state onto a restored session.
   *
   * A restored session resumes from the sessionStorage snapshot, row state
   * included — which may be stale: a reviewer can approve or deny, or a
   * release can go live, while the session sits in storage, and the publish
   * page would keep showing the snapshot's state. Every key taken over here
   * is an identity key (see `IDENTITY_KEYS`), so writing them neither
   * dirties the draft nor touches change tracking.
   *
   * Best-effort by design: a failed fetch keeps the snapshot's state rather
   * than breaking `init()`, and a session discarded while the request was
   * in flight is left alone.
   */
  private async refreshServerState(): Promise<void> {
    const id = this.draft.id;
    if (!id) return;
    try {
      const fresh = await getAssistant(id, { include: [...ASSISTANT_EDIT_INCLUDES] });
      if (this.discarded) {
        return;
      }
      this.applyServerState(fresh);
    } catch {
      // Keep the snapshot's state.
    }
  }

  /**
   * Takes the server-owned state of `fresh` over — which rows exist, the
   * draft lock, the review history, the live stage and the permission
   * verdicts — on the draft, the baseline and the session origin alike, so
   * nothing of it reads as a local edit. Locally edited content is kept: the
   * autosave still owns it. A handle the server holds is taken over too,
   * since it is write-once and the local one may predate it.
   */
  private applyServerState(fresh: Assistant): void {
    const serverState: Partial<Assistant> = {
      releaseStage: fresh.releaseStage,
      draftLocked: fresh.draftLocked,
      lockReason: fresh.lockReason,
      draft: fresh.draft,
      release: fresh.release,
      pendingRelease: fresh.pendingRelease,
      reviews: fresh.reviews,
      review: fresh.review,
      warning: fresh.warning,
      actionPermissions: fresh.actionPermissions,
    };
    if (fresh.handle !== null) serverState.handle = fresh.handle;

    this.draft = { ...this.draft, ...serverState };
    this.baseline = { ...this.baseline, ...serverState };
    this.sessionOrigin = { ...this.sessionOrigin, ...serverState };
    this.validator.sessionBaseline = { ...this.validator.sessionBaseline, ...serverState };
    this.setToSession();
  }

  /**
   * Reads the signed-in user's submission block (best effort): the block
   * index is policy-scoped, so everyone sees at least their own row. The
   * publish step shows the `blocked` state while one is in force.
   */
  private async loadSubmissionBlock(): Promise<void> {
    try {
      const block = (await listSubmissionBlocks()).find((entry) => entry.liftedAt === null);
      if (!this.discarded) this.submissionBlock = block ? { reason: block.reason } : null;
    } catch {
      // Unknown block state: the server still enforces it on release.
    }
  }

  private removeStoredData() {
    sessionStorage.removeItem(this.STORAGE_KEY);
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
