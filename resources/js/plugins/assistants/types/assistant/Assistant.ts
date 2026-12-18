import z from 'zod';
import AiToolsSchema from '$plugins/core/schemas/resources/ai-tools.schema.js';
import { UploadFileSchema } from '../UploadFile';
import { AssistantAvatarSchema } from './AssistantAvatar';
import { AssistantFeedbackSchema } from './AssistantFeedback';
import { AssistantCategorySchema } from './AssistantCategory';
import { CreatorSchema } from './Creator';
import { ReleaseMode } from './ReleaseMode';
import { ReviewSchema } from './Review';
import { RiskLevel } from './RiskLevel';
import { AssistantTagSchema } from './AssistantTag';
import { AssistantVersionSchema } from './Version';
import {AiModelDescription} from '$plugins/core/schemas/resources/ai-model-descriptions.js';

/** Why an assistant's draft is read-only right now. */
export const DraftLockReasonSchema = z.enum(['review_pending', 'release_in_preparation']);
export type DraftLockReason = z.infer<typeof DraftLockReasonSchema>;

/**
 * The single working shape of an assistant across the whole app — list, card,
 * detail, and the builder all consume this exact object.
 *
 * An assistant is a stable **identity** (handle, owner) with **content rows**
 * (`draft`, `release`, `pendingRelease`). The flat content fields below
 * (`name`, `systemPrompt`, …) are those of one row: the draft when the
 * request included it (the builder), otherwise the live release (store,
 * card, detail). The rows themselves are described by the `draft` / `release`
 * / `pendingRelease` fields.
 *
 * It mirrors the JSON:API resource *after* the client has deserialized it.
 * Read paths (`getAssistant`, `listAssistants`) hand these straight through;
 * the builder builds/serializes them via `assistantToApi`
 * (`assistantFromApi` / `assistantToApi`).
 *
 * `id` is a string because JSON:API resource ids are strings on the wire.
 *
 * Optional (`?`) fields are the ones only some endpoints include — they depend
 * on the request's `include`/permissions, so a missing key means "not loaded",
 * not "empty". Nullable fields are always present but may carry no value.
 */
declare module '$lib/kernel/extendableTypes.js' {
    interface HawkiResourceSchemas {
        'assistants': Assistant;
    }
}

export const AssistantSchema = z.object({
    id: z.string().nullable(),

    // ─── Identity ───────────────────────────────────────────────────────────

    /** URL-safe short name; `null` until picked. Writable while the assistant drafts, frozen once a release is pending or exists. */
    handle: z.string().nullable(),

    /**
     * Visibility of the live release row — `draft` while nothing is released.
     * Server-owned: it changes only through the release pipeline or an
     * unpublish, never through an edit.
     */
    releaseStage: z.enum(ReleaseMode),

    /** Whether the draft row is read-only right now; derived server-side. */
    draftLocked: z.boolean(),
    lockReason: DraftLockReasonSchema.nullable(),

    /** The assistant's editable draft row; `null` until one exists. */
    draft: AssistantVersionSchema.nullable(),
    /** The live release row — what every chat resolves; `null` while unreleased. */
    release: AssistantVersionSchema.nullable(),
    /** The approved row a release is prepared on; only set while a release is in the pipeline. */
    pendingRelease: AssistantVersionSchema.nullable(),

    /** The review history, newest first. Only loaded for the creator / org admins. */
    reviews: z.array(ReviewSchema),
    /** The newest review row — `null` when the assistant was never submitted. */
    review: ReviewSchema.nullable(),

    /** The author's note on the live release, shown to users (the author's own alert). */
    warning: z.string().nullable(),

    createdAt: z.string(),
    updatedAt: z.string(),

    /** Whether the *current* user has favorited this assistant. */
    isFavorite: z.boolean(),

    // ─── Content (of the row this object was read from) ─────────────────────

    name: z.string(),

    systemPrompt: z.string(),
    greeting: z.string(),

    /** One-liner shown on the assistant card. */
    description: z.string(),
    /** Long-form text shown on the detail page. */
    detailDescription: z.string(),

    allowRemix: z.boolean(),
    allowModelSelect: z.boolean(),

    /** Trust & risk classification shown on the detail page. Optional: the
        backend does not yet serve this; it is currently populated from mocks. */
    riskLevel: z.enum(RiskLevel).nullable(),
    riskNote: z.string().nullable(),

    /** Cumulative usage/view count shown on the detail page. Optional: not yet
        served by the backend; currently populated from mocks. */
    usageCount: z.number().nullable(),

    /** Suggested opening prompts, flattened from the `user-prompts` relationship. */
    starterPrompts: z.array(z.string()),

    /** Provider-side model identifier the assistant runs on, e.g. `gpt-4o`. */
    model: z.string(),

    maxTokens: z.number(),
    temp: z.number(),
    topP: z.number(),

    // Assistant settings — each is `null` until the creator picks a value; the
    // selectable options come from `assistantOptionsStore.settings`.
    formality: z.string().nullable(),
    answerStyle: z.string().nullable(),
    language: z.string().nullable(),

    avatar: AssistantAvatarSchema,

    // ─── Relationships ───────────────────────────────────────────────────────

    category: AssistantCategorySchema.nullable(),

    tags: z.array(AssistantTagSchema),
    creator: CreatorSchema,

    /** Author of the assistant this one was remixed from; `null` for originals. */
    remixCreator: CreatorSchema.nullable(),
    /**
     * The assistant this one was remixed from; `null` for originals.
     *
     * Self-referential, so it is declared as a getter — Zod resolves the
     * reference lazily and TypeScript still infers the recursive type.
     */
    get remixedAssistant() {
        return AssistantSchema.nullable();
    },

    /** Knowledge files of the row this object was read from. Only included on the owner-only edit fetch. */
    files: z.array(UploadFileSchema).optional(),

    aiTools: z.array(AiToolsSchema).optional(),

    /**
     * Selected capabilities as capability transfer strings
     * (`capability:<key>:<native|auto|<tool-name>>`), mirrored from the
     * backend's `capabilities` column.
     */
    capabilities: z.array(z.string()).nullable().optional(),

    /** Map of action name → whether the current user may perform it (`edit`, `remix`, ...); `null` when the server did not evaluate permissions. */
    actionPermissions: z.record(z.string(), z.boolean()).nullable(),
    feedbacks: z.array(AssistantFeedbackSchema).optional()
});

export type Assistant = z.infer<typeof AssistantSchema>;

/** Any field of an assistant — what the builder's diffing/`set()` APIs are keyed by. */
export type AssistantKey = keyof Assistant;


