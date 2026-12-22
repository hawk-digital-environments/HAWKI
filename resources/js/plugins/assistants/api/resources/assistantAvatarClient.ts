import type {AssistantAvatar} from "$plugins/assistants/types/assistant/AssistantAvatar";
import {normalizeIconCss} from "$lib/plugins/assistants/presets/backgrounds";
import {logApiError} from "$plugins/assistants/api/errors";
import {getAssistantVersionRow} from "$plugins/assistants/api/resources/assistantsClient";
import {useApp} from "$lib/app/hooks/useApp.svelte.js";
import type {JsonApiResourceBody} from "$plugins/assistants/api/schemas/wireFragments";

const ASSISTANT_AVATARS = "assistant-avatars";

/**
 * The avatar currently stored on one content row — the builder always passes
 * its draft row, since an avatar belongs to a row (`assistant_version`), not
 * to the identity.
 */
export async function getAssistantAvatar(draftRowId: string): Promise<AssistantAvatar | null> {
    const row = await getAssistantVersionRow(draftRowId, "assistant_avatar");
    const wire = row.assistant_avatar;
    if (!wire) return null;

    return {
        id: wire.id,
        name: wire.name,
        iconCss: normalizeIconCss(wire.icon_css)
    };
}

/**
 * Create or update the avatar of one content row (`draftRowId`). An avatar
 * without an id is looked up first: a row has at most one, so a stale or
 * missing id recovers into an update instead of failing on the unique row.
 */
export async function createOrUpdateAssistantAvatar(
    draftRowId: string,
    body: JsonApiResourceBody
): Promise<AssistantAvatar> {
    if (!body.id) {
        const existing = await getAssistantAvatar(draftRowId);
        if (existing?.id) {
            body.id = existing.id;
        } else {
            return await createAssistantAvatar(body);
        }
    }

    try {
        return await updateAssistantAvatar(body.id, body);
    } catch (err) {
        // Stale/invalid id - re-check actual state and recover once
        const existing = await getAssistantAvatar(draftRowId);

        if (!existing?.id) {
            return await createAssistantAvatar(body);
        }
        if (existing.id !== body.id) {
            return await updateAssistantAvatar(existing.id, body);
        }
        throw err;
    }
}

/**
 * `restApi.createResource`/`updateResource` already decode + validate the
 * response through the registered `assistant-avatars` schema (see
 * `AssistantAvatarsSchema` and `RestApi.writeResource`), so the result here
 * is already a mapped `AssistantAvatar` — no manual parsing needed.
 */
async function createAssistantAvatar(body: JsonApiResourceBody): Promise<AssistantAvatar> {
    try {
        return await useApp().restApi.createResource(ASSISTANT_AVATARS, body.attributes ?? {}, {
            relationships: body.relationships,
        });
    } catch (err) {
        throw logApiError("createAssistantAvatar", err);
    }
}

async function updateAssistantAvatar(avatarId: string, body: JsonApiResourceBody): Promise<AssistantAvatar> {
    try {
        return await useApp().restApi.updateResource(ASSISTANT_AVATARS, avatarId, body.attributes ?? {}, {
            relationships: body.relationships,
        });
    } catch (err) {
        throw logApiError("updateAssistantAvatar", err, { avatarId });
    }
}
