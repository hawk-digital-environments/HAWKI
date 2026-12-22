<!--
  @component The assistant review queue: submissions by status, newest
  first, from `GET /assistant-reviews?filter[status]=…`. A row is one
  submission (a review row); its name opens the review detail. Gated by the
  section's permission probe (`null` = probe pending → loading state).
-->
<script lang="ts">
    import {untrack} from 'svelte';
    import type {RouteProps} from '$lib/components/ui/routing/index.js';
    const {}: RouteProps = $props();
    import Page from '$lib/components/ui/page/Page.svelte';
    import PageHeaderBar from '$lib/components/ui/page/PageHeaderBar.svelte';
    import Button from '$lib/components/ui/button/Button.svelte';
    import {BreadcrumbTrail, BreadcrumbItem} from '$plugins/assistants/components/breadcrumb';
    import {adminRegistry} from '$plugins/admin/registry';
    import {useRouter} from '$lib/components/ui/routing/hooks/useRouter.svelte.js';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import {useToastContext} from '$lib/components/ui/toast/ToastContext.svelte.js';
    import Alert from '$lib/components/ui/alert/Alert.svelte';
    import ConfirmDialog from '$lib/components/ui/dialog/ConfirmDialog.svelte';
    import Tabs from '$lib/components/ui/tabs/Tabs.svelte';
    import DataTable from '$lib/components/ui/data-table/DataTable.svelte';
    import type {DataTableColumn, PaginationState} from '$lib/components/ui/data-table/types.js';
    import SquareLock02Icon from '$lib/components/ui/icons/iconset/SquareLock02Icon.svelte';
    import StatusPill from '$plugins/assistants/components/status/StatusPill.svelte';
    import {ReviewStage} from '$plugins/assistants/types/assistant/ReviewStage';
    import {ReviewTransition} from '$plugins/assistants/types/assistant/ReviewTransition';
    import {ApiError} from '$plugins/assistants/api/errors.js';
    import {listReviewQueue, postReviewTransition, type ReviewQueueRow} from '$plugins/assistants/admin/api/reviewClient.js';
    import {mayReviewAssistants} from '$plugins/assistants/admin/reviewPermission.svelte.js';
    import {reviewPillTone} from '$plugins/assistants/components/status/reviewTones.js';
    import {formatDate} from '$lib/utils/date.js';

    const router = useRouter();
    const {__} = useTranslator();
    const toast = useToastContext();

    const STATUS_KEYS = Object.values(ReviewStage);

    // The queue is the admin section's index, so the trail is just the
    // section's own icon — the same row the admin sidebar shows.
    const section = $derived(adminRegistry.sections.find(s => s.id === 'assistants'));

    /** The "All" pseudo-status: no status filter, every accessible submission. */
    type QueueFilter = ReviewStage | 'all';

    let status = $state<QueueFilter>('all');
    let rows = $state<ReviewQueueRow[]>([]);
    let total = $state(0);
    let loading = $state(true);
    let error = $state<string | null>(null);
    let pagination = $state<PaginationState>({pageIndex: 0, pageSize: 25});
    /** The submission whose approval is being withdrawn — disables every row action meanwhile. */
    let aborting = $state<string | null>(null);
    let abortConfirmOpen = $state(false);
    /** The approved row about to go back into review; the confirmation dialog's subject. */
    let abortTarget = $state<ReviewQueueRow | null>(null);

    // The admin surface is gated by the permissions probe; while it is
    // unanswered (null) the loading state shows instead of a no-access flash.
    const mayReview = $derived(mayReviewAssistants());

    const columns = $derived<DataTableColumn<ReviewQueueRow>[]>([
        {id: 'name', accessorFn: row => row.name, header: __('assistants.admin.queue.columns.name')},
        {id: 'handle', accessorFn: row => row.handle, header: __('assistants.admin.queue.columns.handle')},
        {id: 'stage', accessorFn: row => row.requestedStage ?? row.stage, header: __('assistants.admin.queue.columns.stage')},
        {id: 'submittedAt', accessorFn: row => row.submittedAt, header: __('assistants.admin.queue.columns.submitted')},
        {id: 'status', accessorFn: row => row.status, header: __('assistants.admin.queue.columns.status')},
        {id: 'actions', header: ''}
    ]);

    const tabs = $derived([
        {key: 'all', label: __('assistants.admin.queue.tab.all')},
        ...STATUS_KEYS.map(key => ({
            key,
            label: __(`assistants.admin.queue.tab.${key}`)
        }))
    ]);

    async function load(signal?: AbortSignal): Promise<void> {
        loading = true;
        error = null;
        try {
            const page = await listReviewQueue('all' === status ? null : status, {number: pagination.pageIndex + 1, size: pagination.pageSize}, signal);
            rows = page.rows;
            total = page.total;
        } catch (err) {
            if (err instanceof DOMException && err.name === 'AbortError') return;
            error = ApiError.from(err).userMessage;
        } finally {
            loading = false;
        }
    }

    // Reload whenever the tab or the page moves.
    $effect(() => {
        if (mayReview !== true) return;
        void status;
        void pagination.pageIndex;
        void pagination.pageSize;
        const controller = new AbortController();
        untrack(() => void load(controller.signal));
        return () => controller.abort();
    });

    function selectStatus(key: string): void {
        pagination = {...pagination, pageIndex: 0};
        status = key as QueueFilter;
    }

    /**
     * The reviewer's abort: an approved submission whose release is still
     * being prepared goes back into review (the prepared release is dropped).
     * Confirmed first, like the decision page's abort.
     */
    async function abort(row: ReviewQueueRow): Promise<void> {
        aborting = row.reviewId;
        try {
            await postReviewTransition(row.reviewId, ReviewTransition.ABORT);
            toast.success(__('assistants.admin.detail.toast.abort'));
            await load();
        } catch (err) {
            toast.error(`${__('assistants.admin.detail.toast.failed')} ${ApiError.from(err).userMessage}`);
        } finally {
            aborting = null;
        }
    }
</script>

<Page>
    {#snippet header()}
        <PageHeaderBar srHeading={__('assistants.admin.queue.title')}>
            <BreadcrumbTrail>
                <BreadcrumbItem
                    label={section ? __(section.labelKey) : __('assistants.admin.queue.title')}
                    icon={section?.icon}
                    route={section?.route}
                />
            </BreadcrumbTrail>
        </PageHeaderBar>
    {/snippet}
    <div class="page-content">
        <div class="page-intro">
            <p class="page-description">{__('assistants.admin.queue.description')}</p>
            <Button
                variant="stroke"
                size="sm"
                iconLeft={SquareLock02Icon}
                onclick={() => void router.goToRoute('admin.assistants.blocks')}
            >
                {__('assistants.admin.blocks.title')}
            </Button>
        </div>

        {#if mayReview === false}
            <Alert
                tone="error"
                icon={SquareLock02Icon}
                title={__('assistants.admin.queue.no_access')}
            />
        {:else if error}
            <Alert tone="error" title={error} />
        {:else}
            <Tabs
                items={tabs}
                value={status}
                onChange={selectStatus}
                aria-label={__('assistants.admin.queue.tab.label')}
                mode="radio"
                disabled={loading}
            />

            <DataTable
                data={rows}
                {columns}
                caption={__('assistants.admin.queue.title')}
                server={true}
                {total}
                bind:pagination
                {loading}
                empty={__('assistants.admin.queue.empty')}
                cells={{status: statusCell, name: nameCell, stage: stageCell, submittedAt: submittedCell, actions: actionsCell}}
            />
        {/if}
    </div>
</Page>

{#snippet statusCell(row: ReviewQueueRow)}
    <StatusPill tone={reviewPillTone(row.status)} label={__(`assistants.admin.queue.status.${row.status}`)}/>
{/snippet}

{#snippet nameCell(row: ReviewQueueRow)}
    <button type="button" class="name" onclick={() => void router.goToRoute('admin.assistants.changes', {reviewId: row.reviewId})}>
        {row.name}
    </button>
{/snippet}

{#snippet stageCell(row: ReviewQueueRow)}
    {#if row.requestedStage ?? row.stage}{__(`assistants.release_stage.${row.requestedStage ?? row.stage}`)}{:else}—{/if}
{/snippet}

{#snippet submittedCell(row: ReviewQueueRow)}
    {#if row.submittedAt}<time datetime={row.submittedAt}>{formatDate(row.submittedAt)}</time>{:else}—{/if}
{/snippet}

{#snippet actionsCell(row: ReviewQueueRow)}
    {#if row.inPreparation}
        <Button
            variant="stroke"
            size="xs"
            disabled={aborting !== null}
            onclick={() => {
                abortTarget = row;
                abortConfirmOpen = true;
            }}
        >
            {__('assistants.admin.detail.abort')}
        </Button>
    {/if}
{/snippet}

<ConfirmDialog
    bind:open={abortConfirmOpen}
    title={__('assistants.admin.detail.abort_confirm_title')}
    description={__('assistants.admin.detail.abort_description')}
    okLabel={__('assistants.admin.detail.abort')}
    busy={aborting !== null}
    onConfirm={() => abortTarget && abort(abortTarget)}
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

    .page-intro {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--space-4);
        flex-wrap: wrap;
    }

    .page-description {
        margin: 0;
        font-size: var(--font-size-sm);
        color: var(--color-text-muted);
    }

    .name {
        font: inherit;
        background: none;
        border: 0;
        padding: 0;
        cursor: pointer;
        text-decoration: underline;
        text-underline-offset: 2px;
    }
</style>
