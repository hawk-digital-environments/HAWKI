import z from 'zod';
import { ReleaseModeSchema } from './ReleaseMode';
import { ReleaseStateSchema } from './ReleaseState';

/**
 * A content row of an assistant: its `draft`, its live `release`, or the
 * transient `approved` row a release is prepared on. At most one row per
 * state exists per assistant.
 *
 * A row's *content* is flattened onto the `Assistant` domain shape by the
 * wire mapping (`assistants.schema.ts`); this type only describes which row
 * it is. `id` is what the content-row endpoints are addressed by
 * (`PATCH /assistant-versions/{id}`).
 */
export const AssistantVersionSchema = z.object({
    id: z.string(),
    releaseState: ReleaseStateSchema,
    /** Rolling counter; internal bookkeeping — nothing user-facing reads it. */
    version: z.number(),
    /** `draft` on non-release rows; the published stage on a release row. */
    releaseStage: ReleaseModeSchema,
    /** The author's note attached to the submission that produced this row. */
    releaseNote: z.string().nullable(),
    /** The author's notice on a live release; end-user visible. */
    warning: z.string().nullable(),
    publishedAt: z.string().nullable(),
    /** Mirrors the derived draft lock of the assistant this row belongs to. */
    draftLocked: z.boolean(),
    /**
     * Any of the row's knowledge files failed to index. Only meaningful on a
     * prepared release (its files are copied and indexed before it goes
     * live) and only known when the row's attachments were included.
     */
    filesFailed: z.boolean()
});

export type AssistantVersion = z.infer<typeof AssistantVersionSchema>;
