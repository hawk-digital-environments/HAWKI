import z from 'zod';
import type { ShareUserCandidate } from '$plugins/assistants/api/resources/usersClient';
import { WireUserSchema } from '../wireFragments';

/** Viewers use the assistant once the shared stage is approved; co-creators edit it. */
export const AssistantShareRoleSchema = z.enum(['viewer', 'co_creator']);
export type AssistantShareRole = z.infer<typeof AssistantShareRoleSchema>;

/** One person on an assistant's viewer or co-creator list. */
export interface AssistantShare {
    id: string;
    role: AssistantShareRole;
    /** Only present when the request includes `user`. */
    user: ShareUserCandidate | null;
}

/**
 * The `assistant-shares` JSON:API resource (see `AssistantShareSchema::fields()`
 * in `app/JsonApi/V1/AssistantShares/AssistantShareSchema.php`). Registered by
 * `AssistantsPlugin.resourceSchemas()`.
 */
const AssistantSharesSchema = z.object({
    id: z.string(),
    role: AssistantShareRoleSchema,
    user: WireUserSchema.extend({ username: z.string().optional() }).nullable().optional()
}).transform((wire): AssistantShare => ({
    id: wire.id,
    role: wire.role,
    user: wire.user
        ? {
            userId: Number(wire.user.id),
            displayName: wire.user.display_name ?? wire.user.username ?? '',
            username: wire.user.username ?? '',
            avatar: wire.user.avatar ?? null
        }
        : null
}));

export default AssistantSharesSchema;
