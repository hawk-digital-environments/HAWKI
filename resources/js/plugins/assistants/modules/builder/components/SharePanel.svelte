<!--
  @component One of the assistant's people lists (viewers or
  co-creators) in the builder. Loads the shares once and writes every add,
  role change or removal straight away, one share per request: the lists are
  not content, so they never ride the draft's autosave or the review's frozen
  version. With `toggleLabel` the picker sits behind a switch, and switching
  it off clears the list.
-->
<script lang="ts">
    import { untrack } from 'svelte';
    import { useTranslator } from '$lib/app/hooks/useTranslator.svelte.js';
    import { useToastContext } from '$lib/components/ui/toast/ToastContext.svelte.js';
    import Loader from '$lib/components/ui/loader/Loader.svelte';
    import { growTransition } from '$lib/utils/transitions/growTransition';
    import FullWidthToggle from '$plugins/assistants/components/toggle/FullWidthToggle.svelte';
    import PeoplePicker from '$plugins/assistants/components/peoplePicker/PeoplePicker.svelte';
    import { useBuilderContext } from '$plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js';
    import {
        createAssistantShare,
        deleteAssistantShare,
        listAssistantShares,
        updateAssistantShareRole
    } from '$plugins/assistants/api/resources/assistantsClient';
    import type { ShareUserCandidate } from '$plugins/assistants/api/resources/usersClient';
    import type {
        AssistantShare,
        AssistantShareRole
    } from '$plugins/assistants/api/schemas/resources/assistant-shares.schema';
    import { ApiError } from '$plugins/assistants/api/errors';

    interface Props {
        role: AssistantShareRole;
        title: string;
        hint: string;
        emptyText: string;
        /** Puts the picker behind a switch with this label. */
        toggleLabel?: string;
        toggleDescription?: string;
        /** People with this role are shown read-only with `lockedLabel` and kept out of the search. */
        lockedRole?: AssistantShareRole;
        lockedLabel?: string;
    }

    const { role, title, hint, emptyText, toggleLabel, toggleDescription, lockedRole, lockedLabel }: Props = $props();

    const { __ } = useTranslator();
    const toast = useToastContext();
    const builder = useBuilderContext();

    const assistantId = $derived(builder.draft.id);
    const excludeIds = $derived(builder.draft.creator?.id ? [Number(builder.draft.creator.id)] : []);

    /** Every share of the assistant, both roles; the lists below are views of it. */
    let shares = $state.raw<AssistantShare[]>([]);
    let loaded = $state(false);
    let enabled = $state(false);
    let adding = $state(false);

    const usersWithRole = (wanted: AssistantShareRole | undefined): ShareUserCandidate[] =>
        wanted ? shares.flatMap((share) => (share.role === wanted && share.user ? [share.user] : [])) : [];

    const people = $derived(usersWithRole(role));
    const locked = $derived(usersWithRole(lockedRole));

    $effect(() => {
        const id = assistantId;
        if (id) untrack(() => void load(id));
    });

    async function load(id: string): Promise<void> {
        loaded = false;
        try {
            shares = await listAssistantShares(id);
            enabled = people.length > 0;
        } catch (err) {
            toast.error(`${__('assistants.share.load_failed')} ${ApiError.from(err).userMessage}`);
        } finally {
            loaded = true;
        }
    }

    function failed(err: unknown): void {
        toast.error(`${__('assistants.share.save_failed')} ${ApiError.from(err).userMessage}`);
    }

    /** Someone on the other list changes role; anyone else gets a new share. */
    async function add(person: ShareUserCandidate): Promise<void> {
        const id = assistantId;
        if (!id) return;
        const existing = shares.find((share) => share.user?.userId === person.userId);
        adding = true;
        try {
            if (existing) {
                const updated = await updateAssistantShareRole(existing, role);
                shares = shares.map((share) => (share.id === updated.id ? updated : share));
            } else {
                shares = [await createAssistantShare(id, person, role), ...shares];
            }
        } catch (err) {
            failed(err);
        } finally {
            adding = false;
        }
    }

    /** Drops the shares at once and restores any whose delete fails. */
    async function remove(toRemove: AssistantShare[]): Promise<void> {
        const ids = new Set(toRemove.map((share) => share.id));
        shares = shares.filter((share) => !ids.has(share.id));

        const results = await Promise.allSettled(toRemove.map((share) => deleteAssistantShare(share.id)));
        const kept = toRemove.filter((_, index) => results[index].status === 'rejected');
        if (kept.length === 0) return;

        shares = [...kept, ...shares];
        failed((results.find((result) => result.status === 'rejected') as PromiseRejectedResult).reason);
    }

    function removeUser(userId: number): void {
        void remove(shares.filter((share) => share.role === role && share.user?.userId === userId));
    }

    function onToggle(value: boolean): void {
        enabled = value;
        if (!value) void remove(shares.filter((share) => share.role === role));
    }
</script>

<Loader active={!loaded} label={__('assistants.browser.loading')}>
    <div class="share-panel">
        {#if toggleLabel}
            <FullWidthToggle label={toggleLabel} description={toggleDescription} defaultValue={enabled} onchange={onToggle} />
        {/if}

        {#if enabled || !toggleLabel}
            <div class="share-body" transition:growTransition>
                <div class="share-header">
                    <p class="u-label">{title}</p>
                    <p class="share-hint">{hint}</p>
                </div>
                <PeoplePicker
                    {people}
                    {excludeIds}
                    {locked}
                    {lockedLabel}
                    {emptyText}
                    disabled={adding}
                    onadd={(person) => void add(person)}
                    onremove={removeUser}
                />
            </div>
        {/if}
    </div>
</Loader>

<style>
    .share-panel,
    .share-body {
        display: flex;
        flex-direction: column;
        gap: var(--space-3);
    }

    .share-body {
        padding: var(--space-4);
        border: var(--border);
        border-radius: var(--corner-md);
        background: var(--color-surface-raised);
    }

    .share-header {
        display: flex;
        flex-direction: column;
        gap: var(--space-1);
    }

    .share-header .u-label {
        margin: 0;
        font-weight: var(--font-weight-semibold);
    }

    .share-hint {
        margin: 0;
        font-size: var(--font-size-xs);
        color: var(--color-text-muted);
    }
</style>
