import { useApp } from '$lib/app/hooks/useApp.svelte.js';
import {
    buildQueryString,
    type FetchCollectionQuery,
    type FetchResourceQuery
} from '$lib/kernel/api/buildQueryString.js';
import { decodeJsonApiResourceResponse, type JsonApiPagination } from '$lib/kernel/api/jsonApiEncoding.js';
import { extendResourceSchema } from '$lib/kernel/api/jsonApiEncoding.js';
import { logApiError } from '$plugins/assistants/api/errors';
import z from 'zod';
import { ReleaseMode, type Assistant, type AssistantVersion, type Review } from '$plugins/assistants/types/assistant';
import AssistantsSchema, {
    assistantIdentityToApi,
    assistantToApi,
    ASSISTANT_SETTING_KEY_MAP,
    WireVersionRowSchema
} from '$plugins/assistants/api/schemas/resources/assistants.schema.js';
import { AssistantVersionResourceSchema } from '$plugins/assistants/api/schemas/resources/assistant-versions.schema.js';
import { ReviewRowWireSchema, toReview } from '$plugins/assistants/api/schemas/resources/assistant-reviews.schema.js';
import {
    SubmissionBlocksSchema,
    type SubmissionBlock
} from '$plugins/assistants/api/schemas/resources/assistant-submission-blocks.schema.js';
import type { JsonApiResourceBody } from '$plugins/assistants/api/schemas/wireFragments.js';
import { assistantOptionsStore } from '$plugins/assistants/stores/AssistantOptionsStore.svelte.js';

const ASSISTANTS = 'assistants';
const ASSISTANT_VERSIONS = 'assistant-versions';
const ASSISTANT_REVIEWS = 'assistant-reviews';
const ASSISTANT_USER_PROMPTS = 'assistant-user-prompts';
const ASSISTANT_SETTING_VALUES = 'assistant-setting-values';
const ASSISTANT_SUBMISSION_BLOCKS = 'assistant-submission-blocks';

/**
 * Relationships worth loading for a list view: enough to render a card without
 * a follow-up request. Callers can add more via `include`.
 *
 * These names are the JSON:API relationship names declared in
 * `app/JsonApi/V1/Assistants/AssistantSchema.php` — NOT the camelCase field
 * names on {@link Assistant}. Content lives on the release row, so the card's
 * avatar and tags are reached through `release`.
 */
export const ASSISTANT_LIST_INCLUDES = [
    'creator',
    'assistant_category',
    'release.assistant_avatar',
    'release.assistant_tags',
    // Seeds the detail modal's initial render with the source's name, so its
    // opening morph captures the settled layout.
    'remixed_assistant.release'
] as const;

/**
 * Everything the detail page renders unconditionally. `assistant_feedback` is
 * deliberately NOT here: it's a permission-gated relationship
 * (`viewAssistantFeedback` in the resource's `links`), and requesting a
 * denied include rejects the *entire* request with a 403 — not just that one
 * relationship. It's fetched separately, only after the initial response
 * confirms the permission is granted (see `AssistantDetail.svelte`).
 */
export const ASSISTANT_DETAIL_INCLUDES = [
    'creator',
    'assistant_category',
    'release.assistant_tags',
    'release.assistant_avatar',
    // The "Remixed from" box: the source assistant and who made it.
    'remixed_assistant.release',
    'remix_creator'
] as const;

/** One content row's whole content — addressed relative to a row (`draft.…`). */
const CONTENT_ROW_INCLUDES = [
    'assistant_category',
    'assistant_avatar',
    'assistant_tags',
    'assistant_user_prompts',
    'assistant_setting_values.setting',
    'assistant_attachments',
    'ai_tools'
] as const;

/**
 * The builder's edit fetch: the identity with all of its rows, the draft
 * row's whole content, and the review history. Privileged includes — the
 * draft, the prepared release and the reviews are only readable by the
 * creator, edit-granted sharees and org admins.
 */
export const ASSISTANT_EDIT_INCLUDES: readonly string[] = [
    'creator',
    'remix_creator',
    ...CONTENT_ROW_INCLUDES.map((path) => `draft.${path}`),
    'release',
    // The prepared release's files: the publish page reports ones that failed to index.
    'pending_release.assistant_attachments',
    'reviews'
];

/** The content-row relationships the builder reads; addressed on the row itself. */
export const ASSISTANT_ROW_INCLUDES = CONTENT_ROW_INCLUDES;


/**
 * What a card needs of an **unreleased** assistant. Its content lives on the
 * draft row (nothing is released), so owner-facing lists of unreleased
 * assistants — drafts, own submissions — read the draft's display
 * relationships. Privileged: creator, edit-granted sharee, org admin.
 */
export const ASSISTANT_DRAFT_DISPLAY_INCLUDES = [
    'draft.assistant_category',
    'draft.assistant_avatar',
    'draft.assistant_tags'
] as const;

/** The detail page's content of an unreleased assistant: the display relationships plus what only the detail shows. */
export const ASSISTANT_DRAFT_DETAIL_INCLUDES = [
    ...ASSISTANT_DRAFT_DISPLAY_INCLUDES,
    'draft.assistant_user_prompts',
    'draft.assistant_setting_values.setting'
] as const;

export type { SubmissionBlock } from '$plugins/assistants/api/schemas/resources/assistant-submission-blocks.schema.js';

/** One page of assistants plus the server's paging metadata. */
export interface AssistantPage {
    assistants: Assistant[];
    /** `undefined` when the response carried no `meta.page` block. */
    pagination?: JsonApiPagination;
}

/**
 * SvelteKit `load` dependency key for a single assistant.
 *
 * The detail route declares it via `depends()`, so a mutation made elsewhere in
 * the app (e.g. the favourite toggle on an assistant card) can `invalidate()`
 * it. Invalidating additionally discards SvelteKit's preload cache — with
 * `data-sveltekit-preload-data="hover"` the detail `load` already ran while the
 * pointer was over the card, i.e. *before* the toggle, and the click would
 * otherwise reuse that stale result instead of refetching.
 */
export function assistantDependency(id: string): `${string}:${string}` {
    return `hawki:assistant:${id}`;
}

/**
 * Fetch one assistant by id.
 *
 * The whole read path is: `RestApi.getResource` builds the URL and query string
 * → `decodeJsonApiResourceResponse` flattens the JSON:API envelope with `jsona`
 * (attributes and relationship keys stay **snake_case**; includes become nested
 * objects) → {@link AssistantsSchema} validates that wire shape and maps it to
 * the camelCase {@link Assistant}. Nothing else in the app needs to know the
 * wire format.
 *
 * @example
 * const assistant = await getAssistant(id, { include: ASSISTANT_DETAIL_INCLUDES });
 * assistant.systemPrompt;        // mapped from the release row's `system_prompt`
 * assistant.actionPermissions;   // derived from the resource's `_links`
 */
export async function getAssistant(id: string, query?: FetchResourceQuery, signal?: AbortSignal): Promise<Assistant> {
    try {
        return await useApp().restApi.getResource(ASSISTANTS, id, {
            query,
            signal
        });
    } catch (err) {
        throw logApiError('getAssistant', err, { id });
    }
}

/**
 * Fetch a page of assistants.
 *
 * Note the collection shape changed with the new kernel: `getResourceCollection`
 * resolves to a plain **array** carrying extra properties, not a wrapper object.
 * There is no `.getAll()` and no `.pagination` — the items *are* the array and
 * paging lives on `_pagination` (`{page, pages, pageSize, itemCount,
 * hasNextPage, hasPreviousPage}`), put there by `extendResourceCollection` from
 * the response's `meta.page` and `links`.
 *
 * This returns {@link AssistantPage} rather than the raw collection so callers
 * do not have to know that an array can carry metadata.
 *
 * @example
 * const {assistants, pagination} = await listAssistants({
 *     include: ASSISTANT_LIST_INCLUDES,
 *     filter: {name: 'research'},
 *     page: {number: 2, size: 20},
 * });
 */
export async function listAssistants(query?: FetchCollectionQuery): Promise<AssistantPage> {
    try {
        const collection = await useApp().restApi.getResourceCollection(ASSISTANTS, {
            query
        });

        return {
            assistants: Array.from(collection),
            pagination: collection._pagination
        };
    } catch (err) {
        throw err;
    }
}

/**
 * Mints a new assistant: the backend creates the identity together with an
 * empty draft row. Only the identity is written here — its one writable
 * attribute at this point is the handle — so the content starts out blank and
 * is filled in through the draft row's PATCH. Resolves with the full edit
 * fetch, so the builder opens on a record that already carries its draft row.
 */
export async function createAssistant(assistant: Assistant): Promise<Assistant> {
    let id: string;
    try {
        const created = await useApp().restApi.createResource(ASSISTANTS, assistantIdentityToApi(assistant).attributes ?? {});
        id = created.id;
    } catch (err) {
        throw logApiError('createAssistant', err);
    }

    return getAssistant(id, {include: [...ASSISTANT_EDIT_INCLUDES]});
}

/**
 * Persists a change to the assistant's **identity** — which means its
 * `handle`. Repeatable until the assistant is released; from then on the
 * server answers `422` with the cause. Content never travels through here,
 * see {@link updateAssistantVersion}.
 */
export async function updateAssistant(id: string, body: JsonApiResourceBody): Promise<Assistant> {
    try {
        return await useApp().restApi.updateResource(ASSISTANTS, id, body.attributes ?? {}, {
            relationships: body.relationships
        });
    } catch (err) {
        throw logApiError('updateAssistant', err, { id });
    }
}

/**
 * Persists a partial (or full) change to a **content row** — the builder's
 * autosave. `body` is whatever {@link assistantToApi} produced — `attributes`
 * and `relationships` are sent in the same PATCH so a single autosave cycle can
 * update scalar fields (`name`, `temp`, ...) and relationships
 * (`assistant_category`, `assistant_tags`, `ai_tools`) together.
 *
 * The server only accepts content on a draft row that is not locked; any
 * other row answers 422.
 */
export async function updateAssistantVersion(versionId: string, body: JsonApiResourceBody): Promise<AssistantVersion> {
    try {
        return await useApp().restApi.updateResource(ASSISTANT_VERSIONS, versionId, body.attributes ?? {}, {
            relationships: body.relationships
        });
    } catch (err) {
        throw logApiError('updateAssistantVersion', err, { versionId });
    }
}

/**
 * Deletes an assistant — the whole identity with every content row, its files
 * and datasets. Creator-only server-side (`AssistantPolicy::delete`), used to
 * permanently discard a draft the user abandoned in the builder.
 */
export async function deleteAssistant(id: string): Promise<void> {
    try {
        await useApp().restApi.deleteResource(ASSISTANTS, id);
    } catch (err) {
        throw logApiError('deleteAssistant', err, { id });
    }
}

/**
 * Requests a release via the dedicated `actions/release` endpoint. A public
 * target (`organizational` / `federated`) opens a review; a private target
 * starts the release pipeline right away. Either way the live release is not
 * touched — the new content goes live through the pipeline's swap.
 *
 * `release_stage` is not writable on any resource (`ReleaseAssistantRequest`
 * validates exactly `data.attributes.release_stage`), so it can't be sent
 * through {@link updateAssistantVersion}.
 *
 * Resolves with the identity as the server holds it afterwards, fetched with
 * the same {@link ASSISTANT_EDIT_INCLUDES} the builder opened on — the draft
 * is locked now, the new review is in `reviews`, a private release shows as
 * `pendingRelease` — so one call leaves the builder's state consistent.
 */
export async function requestAssistantRelease(
    assistantId: string,
    stage: ReleaseMode,
    note?: string | null
): Promise<Assistant> {
    // Optional release note ("What has changed?"); the backend trims it and
    // treats blank as "no note", so it is simply omitted when empty.
    const trimmed = note?.trim();
    try {
        return await useApp().restApi.postToResourceAction(
            ASSISTANTS,
            `${assistantId}/actions/release?include=${encodeURIComponent(ASSISTANT_EDIT_INCLUDES.join(','))}`,
            {
                data: {
                    type: 'assistants',
                    attributes: {
                        release_stage: stage,
                        ...(trimmed ? { note: trimmed } : {})
                    }
                }
            },
            {
                beforeSchema: decodeJsonApiResourceResponse,
                schema: extendResourceSchema(AssistantsSchema)
            }
        );
    } catch (err) {
        throw logApiError('requestAssistantRelease', err, { id: assistantId, stage });
    }
}

/**
 * Creates a fresh draft for the assistant: cloned from its live release, or
 * empty when nothing is released yet. Replaces a draft that already exists.
 * Resolves with the new draft row's id.
 */
export async function createDraft(assistantId: string): Promise<string> {
    try {
        const row = await useApp().restApi.createResource(
            ASSISTANT_VERSIONS,
            {},
            {relationships: {assistant: {data: {type: ASSISTANTS, id: assistantId}}}}
        );
        return row.id;
    } catch (err) {
        throw logApiError('createDraft', err, { assistantId });
    }
}

/**
 * Discards a draft row (the builder exit's "decline"). The live release, if
 * any, is untouched. Only draft rows can be discarded.
 */
export async function discardDraft(versionId: string): Promise<void> {
    try {
        await useApp().restApi.deleteResource(ASSISTANT_VERSIONS, versionId);
    } catch (err) {
        throw logApiError('discardDraft', err, { versionId });
    }
}

/**
 * Sets (or clears) the author's notice on the **live release** row — the one
 * field of a release row that is writable, by the author or an org admin and
 * without a review round.
 */
export async function setWarning(versionId: string, warning: string | null): Promise<void> {
    try {
        await useApp().restApi.updateResource(ASSISTANT_VERSIONS, versionId, { warning });
    } catch (err) {
        throw logApiError('setWarning', err, { versionId });
    }
}

/** Org-admin demotion: the live release's visibility drops to `private`. */
export async function unpublishAssistant(assistantId: string, note?: string | null): Promise<void> {
    const trimmed = note?.trim();
    try {
        await useApp().restApi.postToResourceAction(ASSISTANTS, `${assistantId}/actions/unpublish`, {
            data: {
                type: ASSISTANTS,
                attributes: trimmed ? { note: trimmed } : {}
            }
        });
    } catch (err) {
        throw logApiError('unpublishAssistant', err, { id: assistantId });
    }
}

/** Stops a private release that is still in preparation; the live release stays. */
export async function abortRelease(assistantId: string): Promise<void> {
    try {
        await useApp().restApi.postToResourceAction(ASSISTANTS, `${assistantId}/actions/abort-release`, {
            data: { type: ASSISTANTS, id: assistantId }
        });
    } catch (err) {
        throw logApiError('abortRelease', err, { id: assistantId });
    }
}

/** Cancels a submission the author wants back: only while no reviewer picked it up (`open`). */
export async function cancelReview(reviewId: string): Promise<Review> {
    return postReviewTransition(reviewId, 'cancel');
}

/** The transitions a review row can take; who may trigger which is the server's call. */
export type ReviewTransition = 'open' | 'approve' | 'deny' | 'cancel' | 'abort';

/**
 * A transition answers with the review row. `fetch` runs the JSON:API
 * decoder first (`beforeSchema`) and hands the schema the decoded resource,
 * so this validates that resource — with the submitted content row asked
 * for in the include, so `versionId` is set.
 */
const ReviewTransitionResponseSchema = ReviewRowWireSchema.transform(toReview);

/**
 * Triggers a review transition — a data-less `POST …/transitions/{name}`.
 * The server decides whether the transition is legal from the row's current
 * state and whether the caller may trigger it; a denial needs its `message`
 * written first (see {@link updateReviewMessage}). Resolves with the review as
 * the server now holds it.
 */
export async function postReviewTransition(reviewId: string, transition: ReviewTransition, signal?: AbortSignal): Promise<Review> {
    try {
        return await useApp().restApi.postToResourceAction(
            ASSISTANT_REVIEWS,
            `${reviewId}/transitions/${transition}?include=assistant_version`,
            {},
            { beforeSchema: decodeJsonApiResourceResponse, schema: ReviewTransitionResponseSchema, signal }
        );
    } catch (err) {
        throw logApiError('postReviewTransition', err, { reviewId, transition });
    }
}

/**
 * Writes the reviewer's message on a review row — its only writable field.
 * Required before a denial, optional otherwise. Decisions themselves are
 * transitions ({@link postReviewTransition}).
 */
export async function updateReviewMessage(reviewId: string, message: string): Promise<void> {
    try {
        await useApp().restApi.updateResource(ASSISTANT_REVIEWS, reviewId, { message });
    } catch (err) {
        throw logApiError('updateReviewMessage', err, { reviewId });
    }
}

/**
 * The submission blocks the signed-in user may see: an org admin gets every
 * block of their organizations' users, everyone else exactly their own row
 * (so a blocked author can see why). Newest first, the lifted ones included.
 */
export async function listSubmissionBlocks(signal?: AbortSignal): Promise<SubmissionBlock[]> {
    try {
        const raw = await useApp().restApi.getResourceCollection(ASSISTANT_SUBMISSION_BLOCKS, {
            query: { include: ['user', 'blocked_by_user'], sort: ['-created_at'] },
            signal,
            validateSchema: false
        });
        return SubmissionBlocksSchema.parse(Array.from(raw) as unknown[]);
    } catch (err) {
        throw logApiError('listSubmissionBlocks', err);
    }
}

/** Blocks a user from creating assistants and submitting releases; `reason` is shown to them. */
export async function blockUser(userId: string, reason: string): Promise<void> {
    try {
        await useApp().restApi.postToResourceAction(ASSISTANT_SUBMISSION_BLOCKS, 'actions/block', {
            data: { type: ASSISTANT_SUBMISSION_BLOCKS, attributes: { userId: Number(userId), reason } }
        });
    } catch (err) {
        throw logApiError('blockUser', err, { userId });
    }
}

/** Lifts a user's active block. */
export async function unblockUser(userId: string): Promise<void> {
    try {
        await useApp().restApi.postToResourceAction(ASSISTANT_SUBMISSION_BLOCKS, 'actions/unblock', {
            data: { type: ASSISTANT_SUBMISSION_BLOCKS, attributes: { userId: Number(userId) } }
        });
    } catch (err) {
        throw logApiError('unblockUser', err, { userId });
    }
}

/**
 * Remixes an assistant into a fresh, personally-owned draft via the
 * `actions/remix` endpoint. The action response isn't JSON:API-decoded (see
 * {@link RestApi.postToResourceAction}), so this only reads the new
 * resource's raw `data.id` off it and refetches the full, mapped assistant
 * through {@link getAssistant} — mirroring the fetch-then-map shape every
 * other read in this file already goes through.
 */
export async function requestRemix(id: string): Promise<Assistant> {
    try {
        const response = await useApp().restApi.postToResourceAction(ASSISTANTS, `${id}/actions/remix`, { data: {} });
        return await getAssistant(response.data.id, {
            include: [...ASSISTANT_EDIT_INCLUDES]
        });
    } catch (err) {
        throw logApiError('requestRemix', err, { id });
    }
}

/**
 * The raw wire of one content row — for the sub-resource lookups below, which
 * need row ids the domain shape discards (setting-value rows, prompt rows,
 * the row's avatar). `include` addresses the row itself
 * (`assistant_user_prompts`, `assistant_setting_values.setting`, …).
 */
export async function getAssistantVersionRow(versionId: string, include: string): Promise<z.infer<typeof WireVersionRowSchema>> {
    const raw = await useApp().restApi.getResource(ASSISTANT_VERSIONS, versionId, {
        query: { include },
        validateSchema: false
    });
    return WireVersionRowSchema.parse(raw);
}

/**
 * Sets one setting value (formality / language / answer length) on a content
 * row. `assistant-setting-values` is a separate resource keyed by
 * `(assistant_version, setting)` with a uniqueness constraint enforced
 * server-side (see `AssistantSettingValueRequest::rules()`), so this is an
 * upsert: PATCH the existing row's `value` if one exists for this key,
 * otherwise POST a new row with both relationships.
 *
 * The domain `Assistant` only ever carries the *flattened* value
 * (`formality`/`answerStyle`/`language`) — `assistants.schema.ts`'s
 * transform consumes `assistant_setting_values` to produce it and discards
 * the row ids. Finding the existing row therefore needs a raw fetch of the row
 * the draft is.
 */
export async function updateAssistantSetting(
    draftRowId: string,
    settingKey: 'formality' | 'language' | 'answerStyle',
    settingValue: string
): Promise<void> {
    try {
        const apiKey = ASSISTANT_SETTING_KEY_MAP[settingKey];
        if (!apiKey) return;

        const setting = assistantOptionsStore.settings.find((s) => s.key === apiKey);
        if (!setting) {
            throw new Error(`Unknown assistant setting "${apiKey}" (has assistantOptionsStore.load() run?)`);
        }

        const wire = await getAssistantVersionRow(draftRowId, 'assistant_setting_values.setting');
        const existing = wire.assistant_setting_values?.find((sv) => sv.setting?.key === apiKey);

        if (existing) {
            await useApp().restApi.updateResource(ASSISTANT_SETTING_VALUES, existing.id, {
                value: settingValue
            });
        } else {
            await useApp().restApi.createResource(
                ASSISTANT_SETTING_VALUES,
                {
                    value: settingValue
                },
                {
                    relationships: {
                        assistant_version: { data: { type: ASSISTANT_VERSIONS, id: draftRowId } },
                        setting: { data: { type: 'assistant-settings', id: setting.id } }
                    }
                }
            );
        }
    } catch (err) {
        throw logApiError('updateAssistantSetting', err, { draftRowId, settingKey });
    }
}

export async function createAssistantPrompts(draftRowId: string, promptsAdded: ReadonlyArray<string>): Promise<void> {
    try {
        await Promise.all(
            promptsAdded.map((text) =>
                useApp().restApi.createResource(
                    ASSISTANT_USER_PROMPTS,
                    { text },
                    {
                        relationships: {
                            assistant_version: { data: { type: ASSISTANT_VERSIONS, id: draftRowId } }
                        }
                    }
                )
            )
        );
    } catch (err) {
        throw logApiError('createAssistantPrompts', err, { draftRowId });
    }
}

/**
 * Prompts are tracked by their text (see `Assistant.starterPrompts:
 * string[]`), not by id, so removal needs the same raw-wire lookup as
 * {@link updateAssistantSetting} to resolve which `assistant-user-prompts`
 * rows to delete.
 */
export async function removeAssistantPrompts(draftRowId: string, promptsRemoved: ReadonlyArray<string>): Promise<void> {
    try {
        const wire = await getAssistantVersionRow(draftRowId, 'assistant_user_prompts');
        const promptsToRemoveSet = new Set(promptsRemoved);
        const toRemove = (wire.assistant_user_prompts ?? []).filter((p) => promptsToRemoveSet.has(p.text));
        await Promise.all(toRemove.map((p) => useApp().restApi.deleteResource(ASSISTANT_USER_PROMPTS, p.id)));
    } catch (err) {
        throw logApiError('removeAssistantPrompts', err, { draftRowId });
    }
}

export async function toggleAssistantFavorite(assistant: Assistant, active: boolean): Promise<void> {
    if (!assistant.id) return;
    const action = `${assistant.id}/actions/favorite`;
    try {
        if (active) {
            await useApp().restApi.postToResourceAction(ASSISTANTS, action, { data: {} });
        } else {
            await useApp().restApi.deleteFromResourceAction(ASSISTANTS, action);
        }
    } catch (err) {
        throw logApiError('toggleAssistantFavorite', err, {
            id: assistant.id,
            active
        });
    }
}

// ─── Sharing ────────────────────────────────────────────────────────────────

/** One entry of the assistant's share list, as answered by `actions/share`. */
export interface AssistantShareEntry {
    userId: number;
    displayName: string;
    username: string;
    canEdit: boolean;
    avatar: string | null;
}

// The share action answers a JSON:API relationship document: linkage with
// the per-member `can_edit` meta, plus `included` user stubs. Joining them
// yields the dialog's flat share entries.
const SharesResponseSchema = z.object({
    data: z.array(
        z.object({
            type: z.literal('users'),
            id: z.string(),
            meta: z.object({can_edit: z.boolean()})
        })
    ),
    included: z.array(
        z.object({
            type: z.literal('users'),
            id: z.string(),
            attributes: z.object({
                display_name: z.string(),
                username: z.string(),
                avatar: z.string().nullable()
            })
        })
    )
}).transform((wire): {data: AssistantShareEntry[]} => {
    const attributesById = new Map(wire.included.map((user) => [user.id, user.attributes]));

    return {
        data: wire.data.flatMap((identifier) => {
            const attributes = attributesById.get(identifier.id);
            if (!attributes) return [];

            return [{
                userId: Number(identifier.id),
                displayName: attributes.display_name,
                username: attributes.username,
                canEdit: identifier.meta.can_edit,
                avatar: attributes.avatar
            }];
        })
    };
});

/**
 * The assistant's current share list — creator-only (`listShares` gate, see
 * `actionPermissions.listShares` on the assistant resource).
 */
export async function listAssistantShares(id: string, signal?: AbortSignal): Promise<AssistantShareEntry[]> {
    try {
        const response = await useApp().restApi.getFromResourceAction(ASSISTANTS, `${id}/actions/share`, {
            schema: SharesResponseSchema,
            signal
        });
        return response.data;
    } catch (err) {
        throw logApiError('listAssistantShares', err, { id });
    }
}

/**
 * Replaces the share list wholesale: attach new, update `canEdit` flags,
 * detach absent. Sends a JSON:API relationship document (linkage with the
 * per-member `can_edit` meta) and answers with the resulting list, so the
 * caller can adopt the server's state without a follow-up fetch.
 */
export async function syncAssistantShares(
    id: string,
    shares: ReadonlyArray<{ userId: number; canEdit: boolean }>
): Promise<AssistantShareEntry[]> {
    try {
        const response = await useApp().restApi.postToResourceAction(
            ASSISTANTS,
            `${id}/actions/share`,
            {
                data: shares.map((share) => ({
                    type: 'users',
                    id: String(share.userId),
                    meta: {can_edit: share.canEdit}
                }))
            },
            { schema: SharesResponseSchema }
        );
        return response.data;
    } catch (err) {
        throw logApiError('syncAssistantShares', err, { id, count: shares.length });
    }
}

/** A freshly minted share link; the plain token is only ever answered once. */
export interface AssistantShareLink {
    token: string;
    canEdit: boolean;
    expiresAt: string;
}

const ShareLinkResponseSchema = z.object({
    data: z.object({
        token: z.string(),
        can_edit: z.boolean(),
        expires_at: z.string()
    })
}).transform((wire): AssistantShareLink => ({
    token: wire.data.token,
    canEdit: wire.data.can_edit,
    expiresAt: wire.data.expires_at
}));

/**
 * Mints a new multi-use, expiring share link — creator-only. Whoever redeems
 * it joins the share list with the link's `canEdit` grant.
 */
export async function createAssistantShareLink(id: string, canEdit: boolean): Promise<AssistantShareLink> {
    try {
        return await useApp().restApi.postToResourceAction(
            ASSISTANTS,
            `${id}/actions/share-link`,
            { data: { can_edit: canEdit } },
            { schema: ShareLinkResponseSchema }
        );
    } catch (err) {
        throw logApiError('createAssistantShareLink', err, { id });
    }
}

/**
 * Redeems a share link token: the signed-in user joins the link's assistant's
 * share list. Resolves with the assistant's id.
 */
export async function redeemAssistantShareLink(token: string): Promise<string> {
    try {
        const response = await useApp().restApi.postToResourceAction(
            ASSISTANTS,
            'actions/redeem-share-link',
            { data: { token } },
            { schema: z.object({ data: z.object({ id: z.string() }) }) }
        );
        return response.data.id;
    } catch (err) {
        throw logApiError('redeemAssistantShareLink', err, {});
    }
}

/** Revokes every outstanding share link of the assistant, creator-only. */
export async function invalidateAssistantShareLink(id: string): Promise<void> {
    if (!id) return;
    try {
        await useApp().restApi.deleteFromResourceAction(ASSISTANTS, `${id}/actions/share-link`);
    } catch (err) {
        throw logApiError('invalidateAssistantShareLink', err, { id });
    }
}

/**
 * The handle-namespace probe (`GET /assistants/actions/handles`): which of
 * the given candidate handles already exist — globally, regardless of
 * visibility, answered with the handles only. One request resolves a
 * derived handle up front; the save's unique validation stays the
 * authority for races.
 */
export async function fetchExistingHandles(candidates: readonly string[], signal?: AbortSignal): Promise<string[]> {
    const handles = [...new Set(candidates.filter((candidate) => candidate !== ''))];
    if (handles.length === 0) return [];

    try {
        const response = await useApp().restApi.fetch(
            `/api/hawki/v1/assistants/actions/handles${buildQueryString({ handles: handles.join(',') })}`,
            { schema: HandlesResponseSchema, signal }
        );
        return response.data;
    } catch (err) {
        throw logApiError('fetchExistingHandles', err, { handles });
    }
}

const HandlesResponseSchema = z.object({ data: z.array(z.string()) });
