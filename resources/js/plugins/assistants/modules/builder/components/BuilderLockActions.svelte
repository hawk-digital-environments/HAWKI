<!--
  @component The author's actions that stay allowed while the draft is
  locked: withdrawing an open submission, and stopping a private release that
  is still being prepared. A locked draft makes the page content inert, so
  these must live outside it — the layout renders this beside its lock banner.
-->
<script lang="ts">
    import Button from '$lib/components/ui/button/Button.svelte';
    import {useBuilderContext} from '$plugins/assistants/modules/builder/contexts/BuilderContext.svelte.js';
    import {canAbortRelease, canCancelSubmission} from '$plugins/assistants/modules/builder/contexts/builderReleaseState';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';

    const {__} = useTranslator();
    const builder = useBuilderContext();
</script>

{#if canCancelSubmission(builder.draft)}
    <div>
        <Button variant="stroke" size="sm" onclick={() => void builder.cancelSubmission()}>
            {__('assistants.builder.publish.cancel_review')}
        </Button>
    </div>
{:else if canAbortRelease(builder.draft)}
    <div>
        <Button variant="stroke" size="sm" onclick={() => void builder.abortRelease()}>
            {__('assistants.builder.publish.abort_release')}
        </Button>
    </div>
{/if}
