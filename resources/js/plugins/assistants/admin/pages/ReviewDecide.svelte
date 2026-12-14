<!--
  @component Review step 2 "Review": the decision surface, styled like the
  builder's publish step — the decision as a card radio group ("Choose the
  publishing path" pattern: icon, label, description per option) with the
  message as a builder-style field. An open submission is first taken into
  review (here or from the step footer); only then can it be decided. A
  decided submission is read-only history: its verdict and the reviewer's
  message sit above the cards. An approved one whose release is still being
  prepared can be taken back into review by withdrawing the approval.
-->
<script lang="ts">
    import type {RouteProps} from '$lib/components/ui/routing/index.js';
    const {}: RouteProps = $props();
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import Textarea from '$lib/components/ui/textarea/Textarea.svelte';
    import Alert from '$lib/components/ui/alert/Alert.svelte';
    import Button from '$lib/components/ui/button/Button.svelte';
    import ConfirmDialog from '$lib/components/ui/dialog/ConfirmDialog.svelte';
    import CheckmarkBadge01Icon from '$lib/components/ui/icons/iconset/CheckmarkBadge01Icon.svelte';
    import TaskEdit01Icon from '$lib/components/ui/icons/iconset/TaskEdit01Icon.svelte';
    import AlertCircleIcon from '$lib/components/ui/icons/iconset/AlertCircleIcon.svelte';
    import RadioSwitch from '$plugins/assistants/components/radioSwitch/RadioSwitch.svelte';
    import RadioOption from '$plugins/assistants/components/radioSwitch/RadioOption.svelte';
    import {useReviewDetailContext} from '$plugins/assistants/admin/contexts/reviewDetailContext.svelte.js';
    import {ReviewStage} from '$plugins/assistants/types/assistant/ReviewStage';
    import {reviewAlertTone} from '$plugins/assistants/components/status/reviewTones.js';
    import {formatDate} from '$lib/utils/date.js';

    const {__} = useTranslator();
    const review = useReviewDetailContext();

    let reasonEl = $state<HTMLTextAreaElement | null>(null);

    const detail = $derived(review.target.value);
    const targetReview = $derived(detail?.review ?? null);

    const isOpen = $derived(targetReview?.status === ReviewStage.OPEN);
    const isInReview = $derived(targetReview?.status === ReviewStage.IN_PROGRESS);
    /** The release is still being prepared: the approval can be withdrawn. */
    const canAbort = $derived(targetReview?.status === ReviewStage.APPROVED && !!detail?.assistant.pendingRelease);

    const DECISIONS = [
        {value: ReviewStage.APPROVED, icon: CheckmarkBadge01Icon},
        {value: ReviewStage.DENIED, icon: AlertCircleIcon}
    ] as const;

    const VERDICT_ICONS = {
        [ReviewStage.OPEN]: TaskEdit01Icon,
        [ReviewStage.IN_PROGRESS]: TaskEdit01Icon,
        [ReviewStage.APPROVED]: CheckmarkBadge01Icon,
        [ReviewStage.DENIED]: AlertCircleIcon,
        [ReviewStage.CANCELED]: TaskEdit01Icon
    } as const;

    /** "Approved on Nov 9, 2026" — a decided state names status and date. */
    const verdictText = $derived.by(() => {
        if (!targetReview) return '';
        const stamp = targetReview.reviewedAt ?? targetReview.submittedAt;
        if (!stamp) return __(`assistants.review.status.${targetReview.status}`);

        return __(`assistants.admin.detail.decided_${targetReview.status}`, {date: formatDate(stamp)});
    });

    /** "Message" vs "Message *" — the mark follows the picked decision card. */
    const reasonRequired = $derived(review.selectedDecision === ReviewStage.DENIED);

    let abortConfirmOpen = $state(false);

    // When the required error appears, the field takes focus so the fix is
    // obvious (typing or picking Approve clears it via the handlers).
    $effect(() => {
        if (review.reasonError) reasonEl?.focus();
    });
</script>

{#if targetReview && !isOpen && !isInReview}
    <Alert
        size="small"
        tone={reviewAlertTone(targetReview.status)}
        icon={VERDICT_ICONS[targetReview.status]}
        title={verdictText}
        description={targetReview.message ?? undefined}
    />
{/if}

{#if isOpen}
    <Alert
        size="small"
        tone="info"
        icon={TaskEdit01Icon}
        title={__('assistants.admin.detail.start_review')}
        description={__('assistants.admin.detail.start_review_description')}
    />
    <div>
        <Button
            variant="accent"
            iconLeft={CheckmarkBadge01Icon}
            disabled={review.deciding}
            onclick={() => void review.start()}
        >
            {__('assistants.admin.detail.start_review')}
        </Button>
    </div>
{:else if canAbort}
    <Alert
        size="small"
        tone="info"
        icon={CheckmarkBadge01Icon}
        title={__('assistants.admin.detail.pending_release')}
        description={__('assistants.admin.detail.abort_description')}
    />
    <div>
        <Button
            variant="stroke"
            size="sm"
            disabled={review.deciding}
            onclick={() => (abortConfirmOpen = true)}
        >
            {__('assistants.admin.detail.abort')}
        </Button>
    </div>
{/if}

<div class="input-container">
    <p class="u-label">{__('assistants.admin.detail.decision_title')}</p>
    <RadioSwitch
        value={review.selectedDecision}
        onchange={(value) => {
            review.selectedDecision = value as typeof review.selectedDecision;
            review.reasonError = false;
        }}
        name="review-decision"
    >
        {#each DECISIONS as decision (decision.value)}
            <RadioOption
                value={decision.value}
                icon={decision.icon}
                label={__(`assistants.admin.detail.decision_${decision.value}_label`)}
                description={__(`assistants.admin.detail.decision_${decision.value}_description`)}
                disabled={review.deciding || !isInReview}
            />
        {/each}
    </RadioSwitch>
</div>

<div class="field">
    <label class="u-label" for="review-reason">
        {__('assistants.admin.detail.reason')}{#if reasonRequired}&nbsp;*{/if}
    </label>
    <Textarea
        id="review-reason"
        bind:ref={reasonEl}
        value={review.reason}
        oninput={(event) => review.setReason(event.currentTarget.value)}
        rows={2}
        disabled={review.deciding || !isInReview}
        placeholder={__('assistants.admin.detail.reason_placeholder')}
        aria-required={reasonRequired}
        aria-invalid={review.reasonError}
        aria-describedby={review.reasonError ? 'review-reason-error' : undefined}
    />
    {#if review.reasonError}
        <p class="field-error" id="review-reason-error" role="alert">
            {__('assistants.admin.detail.field_required')}
        </p>
    {/if}
</div>

<ConfirmDialog
    bind:open={abortConfirmOpen}
    title={__('assistants.admin.detail.abort_confirm_title')}
    description={__('assistants.admin.detail.abort_description')}
    okLabel={__('assistants.admin.detail.abort')}
    busy={review.deciding}
    onConfirm={() => review.abort()}
/>

<style>
    .input-container {
        display: flex;
        flex-direction: column;
        gap: var(--space-2);
    }

    .field {
        display: flex;
        flex-direction: column;
        gap: var(--space-2);
    }

    .field-error {
        margin: 0;
        font-size: var(--font-size-xs);
        font-weight: var(--font-weight-medium);
        color: var(--color-error);
    }
</style>
