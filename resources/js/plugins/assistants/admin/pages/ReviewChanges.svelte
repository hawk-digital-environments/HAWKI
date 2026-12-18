<!--
  @component Review step 1 "Changes": a read-only walk through the builder's
  step layouts over the **submitted content row** (a copy of their field sets
  on the row's own wire data — see ReadonlySteps), and the assistant's
  submission history: every review row of the identity, the one under review
  marked. A field diff against the live release is phase 2 (review flags).
-->
<script lang="ts">
    import type {RouteProps} from '$lib/components/ui/routing/index.js';
    const {}: RouteProps = $props();
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import StatusPill from '$plugins/assistants/components/status/StatusPill.svelte';
    import {reviewPillTone} from '$plugins/assistants/components/status/reviewTones.js';
    import {formatDate} from '$lib/utils/date.js';
    import {useReviewDetailContext} from '$plugins/assistants/admin/contexts/reviewDetailContext.svelte.js';
    import ReadonlySteps from '$plugins/assistants/admin/components/readonlySteps/ReadonlySteps.svelte';

    const {__} = useTranslator();
    const review = useReviewDetailContext();

    const detail = $derived(review.target.value);
    const submitted = $derived(detail?.submitted ?? null);
    /** The identity's submissions, newest first — the history this detail is one entry of. */
    const submissions = $derived(detail?.assistant.reviews ?? []);

    // --- Read-only builder steps ---------------------------------------
    // A copy of the builder sections' field sets over the submitted row's
    // own wire data — freely styleable, no builder imports.
    let step = $state(0);
</script>

<div class="grid">
    <article class="card">
        {#if submitted}
            <ReadonlySteps target={submitted} bind:step/>
        {:else}
            <p class="meta">{__('assistants.admin.detail.content_unavailable')}</p>
        {/if}
    </article>

    <article class="card">
        <h2>{__('assistants.admin.detail.history_title')}</h2>
        {#if submissions.length > 0}
            <ol class="rows">
                {#each submissions as submission (submission.id)}
                    <li class="row" class:current={submission.id === detail?.review.id}>
                        <StatusPill
                            tone={reviewPillTone(submission.status)}
                            label={__(`assistants.review.status.${submission.status}`)}
                        />
                        <span class="row-meta">
                            {#if submission.requestedReleaseStage}
                                {__(`assistants.release_stage.${submission.requestedReleaseStage}`)}
                            {/if}
                            {#if submission.submittedAt}
                                · <time datetime={submission.submittedAt}>{formatDate(submission.submittedAt)}</time>
                            {/if}
                        </span>
                        {#if submission.message}
                            <p class="row-message">{submission.message}</p>
                        {/if}
                    </li>
                {/each}
            </ol>
        {:else}
            <p class="meta">{__('assistants.admin.detail.history_empty')}</p>
        {/if}
    </article>
</div>

<style>
    .grid {
        display: grid;
        grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
        gap: var(--space-5);
    }

    @media (--bp-md-and-smaller) {
        .grid {
            grid-template-columns: 1fr;
        }
    }

    .card {
        border: var(--border);
        border-radius: var(--corner-lg);
        background: var(--color-surface-raised);
        padding: var(--space-4);
        display: flex;
        flex-direction: column;
        gap: var(--space-3);
    }

    h2 {
        font-size: var(--font-size-md);
        margin: 0 0 var(--space-3);
    }

    .meta {
        color: var(--color-text-muted);
        font-size: var(--font-size-sm);
        margin: 0;
    }

    .rows {
        display: flex;
        flex-direction: column;
        gap: var(--space-2);
        margin: 0;
        padding: 0;
        list-style: none;
    }

    /* One submission per row: its verdict, the stage it asked for and when, then what the reviewer said. */
    .row {
        display: flex;
        align-items: baseline;
        gap: var(--space-3);
        flex-wrap: wrap;
        padding: var(--space-2);
        border-radius: var(--corner-md);
    }

    .row.current {
        background: var(--color-surface-light);
    }

    .row-meta,
    .row-message {
        color: var(--color-text-muted);
        font-size: var(--font-size-sm);
    }

    .row time {
        font-variant-numeric: tabular-nums;
    }

    .row-message {
        flex-basis: 100%;
        margin: 0;
        color: var(--color-text);
    }
</style>
