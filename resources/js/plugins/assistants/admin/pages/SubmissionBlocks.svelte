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
    import Input from '$lib/components/ui/input/Input.svelte';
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
    import {debounce} from '$lib/utils/debounce';
    import {formatDate} from '$lib/utils/date.js';
    import {ApiError} from '$plugins/assistants/api/errors.js';
    import {
        blockUser,
        listSubmissionBlocks,
        unblockUser,
        type SubmissionBlock
    } from '$plugins/assistants/api/resources/assistantsClient.js';
    import {SEARCH_MIN_LENGTH, searchUsers, type ShareUserCandidate} from '$plugins/assistants/api/resources/usersClient.js';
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
    let query = $state('');
    let results = $state.raw<ShareUserCandidate[]>([]);
    let selected = $state.raw<ShareUserCandidate | null>(null);
    let reason = $state('');
    let formError = $state<string | null>(null);
    let saving = $state(false);

    /** Sequence of the latest search: a slow older answer must not overwrite a newer one. */
    let searchSeq = 0;

    const runSearch = debounce(async (value: string): Promise<void> => {
        const seq = ++searchSeq;
        const trimmed = value.trim();
        selected = null;
        if (trimmed.length < SEARCH_MIN_LENGTH) {
            results = [];
            return;
        }
        try {
            const found = await searchUsers(trimmed);
            if (seq === searchSeq) results = found;
        } catch {
            // The lookup is a convenience; a numeric id still works below.
            if (seq === searchSeq) results = [];
        }
    }, 300);

    /** The user the form addresses: the picked suggestion, or a numeric id typed as is. */
    function targetUserId(): number | null {
        if (selected) return selected.userId;
        const trimmed = query.trim();
        return /^\d+$/.test(trimmed) ? Number(trimmed) : null;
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
            query = '';
            results = [];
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
                        <Input
                            id="block-user"
                            bind:value={query}
                            placeholder={__('assistants.admin.blocks.user_placeholder')}
                            oninput={(event) => void runSearch(event.currentTarget.value)}
                            autocomplete="off"
                        />
                        {#if results.length > 0}
                            <ul class="results">
                                {#each results as candidate (candidate.userId)}
                                    <li>
                                        <button type="button" class="result" onclick={() => { selected = candidate; query = candidate.displayName; results = []; formError = null; }}>
                                            {candidate.displayName} <span class="username">@{candidate.username}</span>
                                        </button>
                                    </li>
                                {/each}
                            </ul>
                        {/if}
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

    .results {
        display: flex;
        flex-direction: column;
        gap: var(--space-1);
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .result {
        font: inherit;
        text-align: start;
        background: none;
        border: 0;
        border-radius: var(--corner-md);
        padding: var(--space-1_5) var(--space-2);
        cursor: pointer;
    }

    .result:hover,
    .result:focus-visible {
        background: var(--color-surface-light);
    }

    .username {
        color: var(--color-text-muted);
        font-size: var(--font-size-xs);
    }

    .form-error {
        margin: 0;
        font-size: var(--font-size-xs);
        font-weight: var(--font-weight-medium);
        color: var(--color-error);
    }
</style>
