<!--
  @component Shared layout of the review detail's step flow (`/admin/assistants
  /:reviewId/changes|review`): owns the review fetch (one request for both
  steps, kept while navigating between them), the page shell with header and
  status alert, the org admin's unpublish action, and the pinned step footer.
  The step pages render inside it and read `useReviewDetailContext()`.
-->
<script lang="ts">
    import type {Snippet} from 'svelte';
    import type {RouteProps} from '$lib/components/ui/routing/index.js';
    const {params, children}: RouteProps<{reviewId: string | string[]}> & {children?: Snippet} = $props();
    import {useRouter} from '$lib/components/ui/routing/hooks/useRouter.svelte.js';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import {useToastContext} from '$lib/components/ui/toast/ToastContext.svelte.js';
    import Page from '$lib/components/ui/page/Page.svelte';
    import PageHeaderBar from '$lib/components/ui/page/PageHeaderBar.svelte';
    import {BreadcrumbTrail, BreadcrumbItem} from '$plugins/assistants/components/breadcrumb';
    import {adminRegistry} from '$plugins/admin/registry';
    import Alert from '$lib/components/ui/alert/Alert.svelte';
    import Button from '$lib/components/ui/button/Button.svelte';
    import ConfirmDialog from '$lib/components/ui/dialog/ConfirmDialog.svelte';
    import SquareLock02Icon from '$lib/components/ui/icons/iconset/SquareLock02Icon.svelte';
    import StatusPill from '$plugins/assistants/components/status/StatusPill.svelte';
    import ReviewStepFooter from '$plugins/assistants/admin/components/ReviewStepFooter.svelte';
    import {createReviewDetailContext, currentReview} from '$plugins/assistants/admin/contexts/reviewDetailContext.svelte.js';
    import {unpublishAssistant} from '$plugins/assistants/admin/api/reviewClient.js';
    import {reviewPillTone} from '$plugins/assistants/components/status/reviewTones.js';
    import {ApiError} from '$plugins/assistants/api/errors.js';

    const {__} = useTranslator();
    const toast = useToastContext();
    const router = useRouter();
    const review = createReviewDetailContext(toast, __, router);

    const detail = $derived(review.target.value);
    const targetReview = $derived(detail?.review ?? null);
    const assistant = $derived(detail?.assistant ?? null);
    /** The submission's note lives on its submitted content row. */
    const submitted = $derived(detail?.submitted ?? null);

    // The queue's section icon stays navigable (back to the queue); the
    // reviewed assistant ends the trail, shown as its avatar.
    const section = $derived(adminRegistry.sections.find(s => s.id === 'assistants'));
    const targetLabel = $derived(submitted?.name || assistant?.handle || __('assistants.admin.detail.title'));
    const targetAvatar = $derived(
        submitted?.assistant_avatar?.icon_css
            ? {iconCss: submitted.assistant_avatar.icon_css, name: submitted.assistant_avatar.name ?? ''}
            : undefined
    );

    $effect(() => {
        const rawId = params?.reviewId;
        const id = Array.isArray(rawId) ? rawId[0] : rawId;
        if (!id) return;

        currentReview.reviewId = id;
        const controller = new AbortController();
        void review.load(id, controller.signal);

        return () => controller.abort();
    });

    /** The org admin's demotion of the live release; nothing to unpublish before a first release. */
    const canUnpublish = $derived(!!assistant?.release);
    let unpublishConfirmOpen = $state(false);
    let unpublishing = $state(false);

    async function onUnpublishConfirm(): Promise<void> {
        if (!assistant) return;
        unpublishing = true;
        try {
            await unpublishAssistant(assistant.id);
        } catch (err) {
            toast.error(`${__('assistants.detail.unpublish_failed')} ${ApiError.from(err).userMessage}`);
            throw err;
        } finally {
            unpublishing = false;
        }
        unpublishConfirmOpen = false;
        toast.success(__('assistants.admin.detail.toast.unpublished'));
        if (review.target.value) await review.load(review.target.value.review.id);
    }
</script>

<Page>
    {#snippet header()}
        <PageHeaderBar srHeading={targetLabel}>
            <BreadcrumbTrail>
                {#if section}
                    <BreadcrumbItem label={__(section.labelKey)} icon={section.icon} route={section.route} />
                {/if}
                <BreadcrumbItem label={targetLabel} avatar={targetAvatar} />
            </BreadcrumbTrail>
        </PageHeaderBar>
    {/snippet}
    <div class="page-content">
        {#if review.loading}
            <p role="status">{__('ui.loading')}</p>
        {:else if review.forbidden}
            <Alert
                tone="error"
                icon={SquareLock02Icon}
                title={__('assistants.admin.detail.no_access')}
            />
        {:else if review.error}
            <Alert tone="error" title={review.error} />
        {:else if detail}
            <header class="meta-header">
                <div class="status-row">
                    {#if targetReview}
                        <StatusPill tone={reviewPillTone(targetReview.status)} label={__(`assistants.review.status.${targetReview.status}`)}/>
                    {/if}
                    {#if detail.inPreparation}
                        <StatusPill tone="info" label={__('assistants.admin.detail.pending_release')}/>
                    {/if}
                    <p class="meta">
                        {__('assistants.detail.meta_creator')}: {assistant?.creator?.displayName ?? '—'}
                        {#if assistant?.release}
                            · {__(`assistants.release_stage.${assistant.release.releaseStage}`)}
                        {/if}
                        {#if targetReview?.requestedReleaseStage}
                            → {__(`assistants.release_stage.${targetReview.requestedReleaseStage}`)}
                        {/if}
                    </p>
                </div>
                {#if submitted?.release_note}
                    <div class="submission-note">
                        <p class="u-label">{__('assistants.admin.detail.note_label')}</p>
                        <p class="note">“{submitted.release_note}”</p>
                    </div>
                {/if}
                {#if canUnpublish}
                    <div>
                        <Button
                            variant="stroke"
                            size="sm"
                            iconLeft={SquareLock02Icon}
                            disabled={unpublishing}
                            onclick={() => (unpublishConfirmOpen = true)}
                        >
                            {__('assistants.admin.detail.unpublish')}
                        </Button>
                    </div>
                {/if}
            </header>

            {@render children?.()}
        {/if}
    </div>
    {#snippet footer()}
        <ReviewStepFooter/>
    {/snippet}
</Page>

<ConfirmDialog
    bind:open={unpublishConfirmOpen}
    title={__('assistants.admin.detail.unpublish_confirm_title')}
    description={__('assistants.admin.detail.unpublish_description')}
    okLabel={__('assistants.admin.detail.unpublish')}
    busy={unpublishing}
    onConfirm={onUnpublishConfirm}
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

    /* The review's one structured header: the current state (status pill,
       creator, stage) above the creator's submission note. */
    .meta-header {
        display: flex;
        flex-direction: column;
        gap: var(--space-2);
    }

    .status-row {
        display: flex;
        align-items: center;
        gap: var(--space-4);
        flex-wrap: wrap;
    }

    .meta {
        color: var(--color-text-muted, inherit);
        font-size: var(--font-size-sm);
        margin: 0;
    }

    .submission-note {
        display: flex;
        flex-direction: column;
        gap: var(--space-1);
    }

    .note {
        margin: 0;
        font-size: var(--font-size-sm);
        line-height: var(--line-height-normal);
        color: var(--color-text);
    }
</style>
