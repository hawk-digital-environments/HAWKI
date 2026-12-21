<!--
  @component The org admin's submission blocks: who may not create assistants
  or submit releases, why, by whom, and since when. A block is set with a
  reason (shown to the blocked user) and lifted again; a lifted block stays
  listed as history. Gated like the review section (`mayReviewAssistants`).
-->
<script lang="ts">
    import type {RouteProps} from '$lib/components/ui/routing/index.js';
    const {}: RouteProps = $props();
    import Page from '$lib/components/ui/page/Page.svelte';
    import PageHeaderBar from '$lib/components/ui/page/PageHeaderBar.svelte';
    import Button from '$lib/components/ui/button/Button.svelte';
    import Combobox, {type ComboboxItemDefinition} from '$lib/components/ui/combobox/Combobox.svelte';
    import Textarea from '$lib/components/ui/textarea/Textarea.svelte';
    import ConfirmDialog from '$lib/components/ui/dialog/ConfirmDialog.svelte';
    import {BreadcrumbTrail, BreadcrumbItem} from '$plugins/assistants/components/breadcrumb';
    import {adminRegistry} from '$plugins/admin/registry';
    import Alert from '$lib/components/ui/alert/Alert.svelte';
    import DataTable from '$lib/components/ui/data-table/DataTable.svelte';
    import type {DataTableColumn} from '$lib/components/ui/data-table/types.js';
    import SquareLock02Icon from '$lib/components/ui/icons/iconset/SquareLock02Icon.svelte';
    import StatusPill from '$plugins/assistants/components/status/StatusPill.svelte';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import {useToastContext} from '$lib/components/ui/toast/ToastContext.svelte.js';
    import {useRouter} from '$lib/components/ui/routing/hooks/useRouter.svelte.js';
    import {formatDate} from '$lib/utils/date.js';
    import {ApiError} from '$plugins/assistants/api/errors.js';
    import {
        blockUser,
        listSubmissionBlocks,
        unblockUser,
        type SubmissionBlock
    } from '$plugins/assistants/api/resources/assistantsClient.js';
    import {SEARCH_MIN_LENGTH, type ShareUserCandidate} from '$plugins/assistants/api/resources/usersClient.js';
    import {UserSearch} from '$plugins/assistants/stores/UserSearch.svelte.js';
    import {mayReviewAssistants} from '$plugins/assistants/admin/reviewPermission.svelte.js';

    const {__} = useTranslator();
    const toast = useToastContext();
    const router = useRouter();

    const section = $derived(adminRegistry.sections.find(s => s.id === 'assistants'));
    const mayReview = $derived(mayReviewAssistants());

    let blocks = $state<SubmissionBlock[]>([]);
    let loading = $state(true);
    let error = $state<string | null>(null);

    const columns = $derived<DataTableColumn<SubmissionBlock>[]>([
        {id: 'user', accessorFn: row => row.user?.displayName ?? row.userId, header: __('assistants.admin.blocks.column.user')},
        {id: 'reason', accessorFn: row => row.reason, header: __('assistants.admin.blocks.column.reason')},
        {id: 'blockedBy', accessorFn: row => row.blockedBy?.displayName ?? '—', header: __('assistants.admin.blocks.column.blocked_by')},
        {id: 'since', accessorFn: row => row.createdAt, header: __('assistants.admin.blocks.column.since')},
        {id: 'status', header: __('assistants.admin.blocks.column.status')},
        {id: 'actions', header: ''}
    ]);

    async function load(signal?: AbortSignal): Promise<void> {
        loading = true;
        error = null;
        try {
            blocks = await listSubmissionBlocks(signal);
        } catch (err) {
            if (err instanceof DOMException && err.name === 'AbortError') return;
            error = ApiError.from(err).userMessage;
        } finally {
            loading = false;
        }
    }

    $effect(() => {
        if (mayReview !== true) return;
        const controller = new AbortController();
        void load(controller.signal);
        return () => controller.abort();
    });

    // --- Set a block: pick the user (search, or a plain id), give a reason ---
    type UserSuggestion = ComboboxItemDefinition & ShareUserCandidate;

    const search = new UserSearch();

    /** The suggestion picked from the list; it stands in for the input until dismissed. */
    let selected = $state.raw<ShareUserCandidate | null>(null);
    let reason = $state('');
    let formError = $state<string | null>(null);
    let saving = $state(false);

    /** What the list offers: the server's matches, unfiltered here, named so a picked one reads like a person. */
    const suggestions = $derived<UserSuggestion[]>(
        search.results.map((candidate): UserSuggestion => ({
            ...candidate,
            value: `${candidate.displayName} (@${candidate.username})`
        }))
    );

    /** The list's note while it has nothing to offer. */
    const listNote = $derived(
        search.searching ? __('assistants.detail.share_searching')
        : search.query.trim().length < SEARCH_MIN_LENGTH
            ? __('assistants.admin.blocks.user_min_length', {min: String(SEARCH_MIN_LENGTH)})
            : __('assistants.detail.share_no_results')
    );

    /** The user the form addresses: the picked suggestion, or a numeric id typed as is. */
    function targetUserId(): number | null {
        if (selected) return selected.userId;
        const trimmed = search.query.trim();
        return /^\d+$/.test(trimmed) ? Number(trimmed) : null;
    }

    /** A picked suggestion replaces the input, and the form error it may have caused goes with it. */
    function pick(suggestion: UserSuggestion): void {
        selected = suggestion;
        formError = null;
        search.reset();
    }

    async function submitBlock(): Promise<void> {
        const userId = targetUserId();
        if (userId === null) {
            formError = __('assistants.admin.blocks.no_user');
            return;
        }
        if ('' === reason.trim()) {
            formError = __('assistants.admin.detail.field_required');
            return;
        }
        saving = true;
        formError = null;
        try {
            await blockUser(String(userId), reason.trim());
            toast.success(__('assistants.admin.blocks.toast.blocked'));
            search.reset();
            selected = null;
            reason = '';
            await load();
        } catch (err) {
            toast.error(`${__('assistants.admin.blocks.toast.failed')} ${ApiError.from(err).userMessage}`);
        } finally {
            saving = false;
        }
    }

    // --- Lift a block ---
    let liftTarget = $state<SubmissionBlock | null>(null);
    let lifting = $state(false);

    async function onLiftConfirm(): Promise<void> {
        if (!liftTarget) return;
        lifting = true;
        try {
            await unblockUser(liftTarget.userId);
        } catch (err) {
            toast.error(`${__('assistants.admin.blocks.toast.failed')} ${ApiError.from(err).userMessage}`);
            throw err;
        } finally {
            lifting = false;
        }
        liftTarget = null;
        toast.success(__('assistants.admin.blocks.toast.unblocked'));
        await load();
    }
</script>

<Page>
    {#snippet header()}
        <PageHeaderBar srHeading={__('assistants.admin.blocks.title')}>
            <BreadcrumbTrail>
                {#if section}
                    <BreadcrumbItem label={__(section.labelKey)} icon={section.icon} route={section.route} />
                {/if}
                <BreadcrumbItem label={__('assistants.admin.blocks.title')} />
            </BreadcrumbTrail>
        </PageHeaderBar>
    {/snippet}
    <div class="page-content">
        <p class="page-description">{__('assistants.admin.blocks.description')}</p>

        {#if mayReview === false}
            <Alert
                tone="error"
                icon={SquareLock02Icon}
                title={__('assistants.admin.queue.no_access')}
            />
        {:else}
            <form class="block-form" onsubmit={(event) => { event.preventDefault(); void submitBlock(); }}>
                <div class="field">
                    <label class="u-label" for="block-user">{__('assistants.admin.blocks.user_label')}</label>
                    {#if selected}
                        <p class="picked">
                            {selected.displayName}
                            <Button variant="ghost" size="xs" onclick={() => (selected = null)}>{__('assistants.publish_dialog.cancel')}</Button>
                        </p>
                    {:else}
                        <Combobox
                            value={search.query}
                            items={suggestions}
                            filterItems={false}
                            onValueChange={(text) => search.type(text)}
                            onSelect={(item) => pick(item as UserSuggestion)}
                            emptyText={listNote}
                            toggleLabel={__('assistants.admin.blocks.user_suggestions')}
                            inputProps={{
                                id: 'block-user',
                                placeholder: __('assistants.admin.blocks.user_placeholder')
                            }}
                        />
                    {/if}
                </div>
                <div class="field">
                    <label class="u-label" for="block-reason">{__('assistants.admin.blocks.reason_label')}</label>
                    <Textarea
                        id="block-reason"
                        bind:value={reason}
                        rows={2}
                        placeholder={__('assistants.admin.blocks.reason_placeholder')}
                        oninput={() => (formError = null)}
                    />
                </div>
                {#if formError}
                    <p class="form-error" role="alert">{formError}</p>
                {/if}
                <div>
                    <Button type="submit" variant="fill" size="sm" disabled={saving}>
                        {__('assistants.admin.blocks.block')}
                    </Button>
                </div>
            </form>

            {#if error}
                <Alert tone="error" title={error} />
            {:else}
                <DataTable
                    data={blocks}
                    {columns}
                    caption={__('assistants.admin.blocks.title')}
                    {loading}
                    empty={__('assistants.admin.blocks.empty')}
                    cells={{user: userCell, since: sinceCell, status: statusCell, actions: actionsCell}}
                />
            {/if}
        {/if}
    </div>
</Page>

{#snippet userCell(row: SubmissionBlock)}
    {row.user?.displayName ?? row.userId}
{/snippet}

{#snippet sinceCell(row: SubmissionBlock)}
    {#if row.createdAt}<time datetime={row.createdAt}>{formatDate(row.createdAt)}</time>{:else}—{/if}
{/snippet}

{#snippet statusCell(row: SubmissionBlock)}
    <StatusPill
        tone={row.liftedAt === null ? 'error' : 'info'}
        label={__(row.liftedAt === null ? 'assistants.admin.blocks.status.active' : 'assistants.admin.blocks.status.lifted')}
    />
{/snippet}

{#snippet actionsCell(row: SubmissionBlock)}
    {#if row.liftedAt === null}
        <Button
            variant="stroke"
            size="xs"
            disabled={lifting}
            onclick={() => (liftTarget = row)}
        >
            {__('assistants.admin.blocks.unblock')}
        </Button>
    {/if}
{/snippet}

<ConfirmDialog
    open={liftTarget !== null}
    onOpenChange={(open) => {
        if (!open) liftTarget = null;
    }}
    title={__('assistants.admin.blocks.unblock_confirm_title')}
    description={liftTarget ? `${liftTarget.user?.displayName ?? liftTarget.userId} — ${liftTarget.reason}` : undefined}
    okLabel={__('assistants.admin.blocks.unblock')}
    busy={lifting}
    onConfirm={onLiftConfirm}
/>

<style>
    .page-content {
        display: flex;
        flex-direction: column;
        gap: var(--space-6);
        max-width: 64rem;
        margin: 0 auto;
        padding: var(--space-8);
    }

    .page-description {
        margin: 0;
        font-size: var(--font-size-sm);
        color: var(--color-text-muted);
    }

    .block-form {
        display: flex;
        flex-direction: column;
        gap: var(--space-4);
        padding: var(--space-4);
        border: var(--border);
        border-radius: var(--corner-lg);
        background: var(--color-surface-raised);
    }

    .field {
        display: flex;
        flex-direction: column;
        gap: var(--space-2);
    }

    .picked {
        display: flex;
        align-items: center;
        gap: var(--space-2);
        margin: 0;
    }

    .form-error {
        margin: 0;
        font-size: var(--font-size-xs);
        font-weight: var(--font-weight-medium);
        color: var(--color-error);
    }
</style>
