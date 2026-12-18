import z from 'zod';
import { ReleaseMode, ReleaseModeSchema } from '$plugins/assistants/types/assistant/ReleaseMode';
import { AssistantVersionSchema, type AssistantVersion } from '$plugins/assistants/types/assistant/Version';

/** `App\Services\Assistant\Values\AssistantReleaseState` on the wire. */
export const AssistantReleaseStateSchema = z.enum(['draft', 'approved', 'release']);
export type AssistantReleaseState = z.infer<typeof AssistantReleaseStateSchema>;

/**
 * The `assistant-versions` JSON:API resource: one content row of an
 * assistant (its draft, its live release, or the approved row a release is
 * prepared on). The row's *content attributes and relationships* are only
 * parsed where they are read — the identity's wire schema extends this shape
 * for its `draft` / `release` / `pending_release` relationships
 * (`assistants.schema.ts`); here they are simply not part of the contract.
 */
export const AssistantVersionResourceSchema = z.object({
    id: z.string(),
    release_state: AssistantReleaseStateSchema.nullable().optional(),
    /** `Number::make('version')` — numeric on the wire. */
    version: z.number().nullable().optional(),
    release_stage: ReleaseModeSchema.nullable().optional(),
    release_note: z.string().nullable().optional(),
    warning: z.string().nullable().optional(),
    published_at: z.string().nullable().optional(),
    draft_locked: z.boolean().nullable().optional()
});

export type AssistantVersionWire = z.infer<typeof AssistantVersionResourceSchema>;

/** Wire row → the domain row descriptor (`types/assistant/Version.ts`). */
export function toAssistantVersion(wire: AssistantVersionWire): AssistantVersion {
    return {
        id: wire.id,
        releaseState: wire.release_state ?? 'draft',
        version: wire.version ?? 0,
        releaseStage: wire.release_stage ?? ReleaseMode.DRAFT,
        releaseNote: wire.release_note ?? null,
        warning: wire.warning ?? null,
        publishedAt: wire.published_at ?? null,
        draftLocked: wire.draft_locked ?? false,
        filesFailed: false
    };
}

/**
 * The registered `assistant-versions` resource schema: validates the wire
 * shape and hands back the row descriptor. Registered by
 * `AssistantsPlugin.resourceSchemas()`.
 */
const AssistantVersionsSchema: z.ZodType<AssistantVersion> = AssistantVersionResourceSchema.transform(toAssistantVersion);

export default AssistantVersionsSchema;

declare module '$lib/kernel/extendableTypes.js' {
    interface HawkiResourceSchemas {
        'assistant-versions': AssistantVersion;
    }
}
