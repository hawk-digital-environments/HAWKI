import z from 'zod';

/**
 * Which kind of content row an `assistant-versions` resource is: the
 * editable draft, the approved row a release is prepared on, or the live
 * release. At most one row per state exists per assistant
 * (`AssistantReleaseState` on the backend).
 *
 * Kept as a TypeScript enum, like {@link ReleaseMode};
 * {@link ReleaseStateSchema} is the matching Zod validator.
 */
export enum ReleaseState {
    DRAFT = 'draft',
    APPROVED = 'approved',
    RELEASE = 'release'
}

export const ReleaseStateSchema = z.enum(ReleaseState);
