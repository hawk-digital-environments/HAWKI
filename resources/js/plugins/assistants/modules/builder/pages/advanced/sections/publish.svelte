<!--
  @component The builder's Publish step: the release + review + pipeline
  status page. What it shows follows the assistant's rows (see
  `builderReleaseState.ts`) — a blocked user, a submission under review, a
  release in preparation, a denial — plus the submission history. The release
  itself is requested from the step footer, which opens the shared publish
  dialog (stage + note).
-->
<script lang="ts">
import Alert from "$lib/components/ui/alert/Alert.svelte";
import Button from "$lib/components/ui/button/Button.svelte";
import BuilderInput from "$plugins/assistants/modules/builder/components/BuilderInput.svelte";
import PublishSummary from "$plugins/assistants/modules/builder/components/PublishSummary.svelte";
import StatusPill from "$plugins/assistants/components/status/StatusPill.svelte";
import {reviewPillTone} from "$plugins/assistants/components/status/reviewTones.js";
import {useBuilderContext} from "$plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js";
import {canAbortRelease, canCancelSubmission} from "$plugins/assistants/modules/builder/contexts/builderReleaseState";
import TaskEdit01Icon from "$lib/components/ui/icons/iconset/TaskEdit01Icon.svelte";
import CheckListIcon from "$lib/components/ui/icons/iconset/CheckListIcon.svelte";
import SquareLock02Icon from "$lib/components/ui/icons/iconset/SquareLock02Icon.svelte";
import AlertCircleIcon from "$lib/components/ui/icons/iconset/AlertCircleIcon.svelte";
import {formatDate} from "$lib/utils/date.js";
import {useTranslator} from "$lib/app/hooks/useTranslator.svelte.js";

/**
 * The kernel's route renderer instantiates page components without passing
 * any props (see core's ChatIndex.svelte), so this interface is intentionally
 * empty.
 */
interface Props {
}

const {}: Props = $props();
const {__} = useTranslator();
const builder = useBuilderContext();

const status = $derived(builder.releaseStatus);
/** The newest submission — its verdict is the one the creator is told about. */
const review = $derived(builder.draft.review ?? null);
const denied = $derived(status === 'denied' ? review : null);
const underReview = $derived(builder.draftLocked && builder.lockReason === 'review_pending');
const prepared = $derived(builder.draft.pendingRelease);

const canAbort = $derived(canAbortRelease(builder.draft));
const canCancel = $derived(canCancelSubmission(builder.draft));
/** The submission history, newest first. */
const timeline = $derived(builder.draft.reviews);
</script>

<div class="page-wrapper">
    <div class="page-content">

        <div class="page-header">
            <h3 class="page-title">{__('assistants.builder.publish.title')}</h3>
            <p class="page-description">
                {denied
                    ? __('assistants.builder.publish.denied.description')
                    : __('assistants.builder.publish.description')}
            </p>
        </div>

        {#if status === 'blocked'}
            <Alert
                tone="error"
                icon={SquareLock02Icon}
                size="small"
                title={__('assistants.builder.publish.state.blocked')}
                description={builder.submissionBlock?.reason}
            />
        {/if}

        <PublishSummary showTriggers={true}/>

        {#if underReview}
            <Alert
                icon={TaskEdit01Icon}
                size="small"
                title={__('assistants.builder.publish.state.under_review')}
                description={__('assistants.builder.publish.locked_hint')}
            />
            {#if canCancel}
                <div>
                    <Button variant="stroke" size="sm" onclick={() => void builder.cancelSubmission()}>
                        {__('assistants.builder.publish.cancel_review')}
                    </Button>
                </div>
            {/if}
        {:else if prepared}
            <Alert
                icon={TaskEdit01Icon}
                size="small"
                title={__('assistants.builder.publish.state.in_preparation')}
                description={prepared.filesFailed
                    ? __('assistants.builder.publish.pipeline_files_failed')
                    : __('assistants.builder.publish.pipeline_in_preparation')}
            />
            {#if canAbort}
                <div>
                    <Button variant="stroke" size="sm" onclick={() => void builder.abortRelease()}>
                        {__('assistants.builder.publish.abort_release')}
                    </Button>
                </div>
            {:else}
                <p class="meta">{__('assistants.builder.publish.pipeline_public_hint')}</p>
            {/if}
        {:else if denied}
            <Alert
                tone="error"
                icon={AlertCircleIcon}
                size="small"
                title={__('assistants.builder.publish.state.denied')}
                description={denied.message ?? undefined}
            />
            <p class="meta">{__('assistants.builder.publish.denied.hint')}</p>
        {/if}

        <BuilderInput
            type="fullWidthToggle"
            label={__('assistants.builder.publish.input_allow_remix')}
            description={__('assistants.builder.publish.input_allow_remix_description')}
            assistantValueKey="allowRemix"
            disabled={builder.draftLocked}
        />

        <!--  ------------------------------------   -->

        <section class="timeline" aria-labelledby="publish-timeline-title">
            <h4 class="u-label" id="publish-timeline-title">{__('assistants.builder.publish.timeline_title')}</h4>
            {#if timeline.length === 0}
                <p class="meta">{__('assistants.builder.publish.timeline_empty')}</p>
            {:else}
                <ol class="rows">
                    {#each timeline as submission (submission.id)}
                        <li class="row">
                            <StatusPill
                                tone={reviewPillTone(submission.status)}
                                label={__(`assistants.review.status.${submission.status}`)}
                            />
                            {#if submission.requestedReleaseStage}
                                <span class="stage">{__(`assistants.release_stage.${submission.requestedReleaseStage}`)}</span>
                            {/if}
                            {#if submission.submittedAt}
                                <time datetime={submission.submittedAt}>{formatDate(submission.submittedAt)}</time>
                            {/if}
                            {#if submission.message}
                                <p class="message">{submission.message}</p>
                            {/if}
                        </li>
                    {/each}
                </ol>
            {/if}
        </section>

        <!--  ------------------------------------   -->

        {#if status !== 'blocked'}
            <Alert
                icon={CheckListIcon}
                size="small"
                title={__('assistants.builder.publish.review_info.title')}
                description={`${__('assistants.builder.publish.review_info.description')} ${__('assistants.builder.publish.review_info.note')}`}
            />
        {/if}
    </div>
</div>

<style>
    .meta {
        margin: 0;
        font-size: var(--font-size-sm);
        color: var(--color-text-muted);
    }

    .timeline {
        display: flex;
        flex-direction: column;
        gap: var(--space-2);
    }

    .rows {
        display: flex;
        flex-direction: column;
        gap: var(--space-3);
        margin: 0;
        padding: 0;
        list-style: none;
    }

    /* One submission per row: verdict, the stage it asked for, when, and what the reviewer said. */
    .row {
        display: grid;
        grid-template-columns: auto auto 1fr;
        align-items: center;
        gap: var(--space-3);
        font-size: var(--font-size-sm);
    }

    .row time {
        color: var(--color-text-muted);
        font-variant-numeric: tabular-nums;
        justify-self: end;
    }

    .message {
        grid-column: 1 / -1;
        margin: 0;
        color: var(--color-text-muted);
    }
</style>
