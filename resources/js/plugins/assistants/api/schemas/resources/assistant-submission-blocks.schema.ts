import z from 'zod';
import { WireUserSchema } from '../wireFragments';

/**
 * The `assistant-submission-blocks` JSON:API resource: one org-admin block
 * per user. It has no single-resource read — only the policy-scoped index
 * (org admins see their organizations' blocks, everyone else exactly their
 * own row) — so this is the index row's shape and its mapping.
 */
export const SubmissionBlockWireSchema = z.object({
    id: z.string(),
    reason: z.string().nullable().optional(),
    /** `null` while the block is in force; the lift's timestamp afterwards. */
    lifted_at: z.string().nullable().optional(),
    created_at: z.string().nullable().optional(),
    /** Present when requested via `include`. */
    user: WireUserSchema.nullable().optional(),
    blocked_by_user: WireUserSchema.nullable().optional()
});

/** One block as the admin's block management lists it. */
export const SubmissionBlockSchema = z.object({
    id: z.string(),
    userId: z.string(),
    reason: z.string(),
    /** `null` while the block is in force; the lift's timestamp afterwards. */
    liftedAt: z.string().nullable(),
    createdAt: z.string().nullable(),
    user: z.object({ id: z.string(), displayName: z.string() }).nullable(),
    blockedBy: z.object({ id: z.string(), displayName: z.string() }).nullable()
});
export type SubmissionBlock = z.infer<typeof SubmissionBlockSchema>;

/** A block's user stub: `display_name` may be absent for the acting admin. */
function toUser(wire: z.infer<typeof WireUserSchema> | null | undefined): { id: string; displayName: string } | null {
    return wire ? { id: wire.id, displayName: wire.display_name ?? '' } : null;
}

/** Wire block row → the domain {@link SubmissionBlock}. */
export function toSubmissionBlock(row: z.infer<typeof SubmissionBlockWireSchema>): SubmissionBlock {
    return {
        id: row.id,
        userId: row.user?.id ?? '',
        reason: row.reason ?? '',
        liftedAt: row.lifted_at ?? null,
        createdAt: row.created_at ?? null,
        user: toUser(row.user),
        blockedBy: toUser(row.blocked_by_user)
    };
}

/** The index (`GET /assistant-submission-blocks`) as a validated, mapped list. */
export const SubmissionBlocksSchema = z.array(SubmissionBlockWireSchema).transform(
    (rows): SubmissionBlock[] => rows.map(toSubmissionBlock)
);

declare module '$lib/kernel/extendableTypes.js' {
    interface HawkiResourceSchemas {
        'assistant-submission-blocks': SubmissionBlock;
    }
}
