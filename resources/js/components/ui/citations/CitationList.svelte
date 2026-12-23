<!--
  @component Renders the "Sources" section below an AI message as a
  disclosure: a trigger drawn in the same chip style as the sources — link
  icon, "Sources", the number of sources, a chevron — that opens a wrapping
  row of `Citation` chips. The section starts collapsed. The trigger toggles
  it; so does an inline `CitationReference` badge, which asks the shared
  `CitationContext` to reveal the list before it scrolls to the chip.

  The chips stay mounted while the section is closed — clipped away and
  `inert`, so they are neither visible nor focusable. The print export prints
  the chat as rendered, so `@media print` lays the row out open regardless.

  Must be rendered inside a `CitationRoot` (a `Citation` chip placed inside
  `children` looks up the shared `CitationContext` on mount and throws
  otherwise), and only when there is at least one citation to show — this
  component renders its trigger unconditionally, it does not hide itself when
  `children` is empty.

  Usage (see `MessageBody.svelte`):

  ```svelte
  <CitationRoot>
      <Markdown message={message} />
      {#if citations.length > 0}
          <CitationList count={citations.length}>
              {#each citations as citation, index (citation.identifier)}
                  <Citation citation={citation} number={index + 1} />
              {/each}
          </CitationList>
      {/if}
  </CitationRoot>
  ```
-->
<script lang="ts">
    import type {Snippet} from 'svelte';
    import {onMount} from 'svelte';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import {useCitationContext} from '$lib/components/ui/citations/CitationContext.js';
    import CitationChip from '$lib/components/ui/citations/CitationChip.svelte';
    import CitationNumber from '$lib/components/ui/citations/CitationNumber.svelte';
    import Link01Icon from '$lib/components/ui/icons/iconset/Link01Icon.svelte';
    import ArrowRight01Icon from '$lib/components/ui/icons/iconset/ArrowRight01Icon.svelte';

    const {__} = useTranslator();
    const citationContext = useCitationContext();

    interface Props {
        /** One or more `Citation` chips to lay out in the row. */
        children: Snippet;
        /** The number of sources, shown on the trigger. */
        count: number;
        /** Heading level of the "Sources" heading; one below the message's own heading. Defaults to 3. */
        headingLevel?: number;
    }

    const {children, count, headingLevel = 3}: Props = $props();

    /** The reader's open/closed choice for this message; collapsed until they make one. */
    let open = $state(false);

    onMount(() =>
        citationContext.onReveal(() => {
            open = true;
        })
    );

    const panelId = $props.id();
    const triggerId = `${panelId}-trigger`;
</script>
<section class="message-citations" class:open>
    <svelte:element this={`h${headingLevel}`} class="message-citations__heading">
        <CitationChip
            tag="button"
            id={triggerId}
            class="message-citations__trigger"
            aria-expanded={open}
            aria-controls={panelId}
            label={__('chat.message.sources')}
            onclick={() => (open = !open)}
        >
            {#snippet icon()}
                <Link01Icon size={12} />
            {/snippet}
            {#snippet trailing()}
                <CitationNumber value={count} />
                <span class="message-citations__chevron" class:open aria-hidden="true"><ArrowRight01Icon size={14} /></span>
            {/snippet}
        </CitationChip>
    </svelte:element>
    <div class="message-citations__panel" id={panelId} role="region" aria-labelledby={triggerId} inert={!open}>
        <div class="message-citations__clip">
            <div class="message-citations__list">
                {@render children?.()}
            </div>
        </div>
    </div>
</section>

<style>
    .message-citations {
        margin-block-start: var(--space-4);
    }

    .message-citations__heading {
        margin: 0;
        /* The chip sets its own type; the heading only places it in the outline. */
        font-size: inherit;
        font-weight: inherit;
    }

    .message-citations__chevron {
        display: inline-flex;
        flex: none;
        transition: transform var(--duration-fast) var(--easing-spring);
    }

    .message-citations__chevron.open { transform: rotate(90deg); }

    .message-citations__panel {
        display: grid;
        /* One track that folds to nothing while its content stays mounted. */
        grid-template-rows: 0fr;
        transition: grid-template-rows var(--duration-extra-fast) var(--easing-out);
    }

    .open .message-citations__panel { grid-template-rows: 1fr; }

    .message-citations__clip {
        min-height: 0;
        overflow: hidden;
    }

    .message-citations__list {
        display: flex;
        flex-wrap: wrap;
        gap: var(--space-2);
        padding-block: var(--space-2) var(--space-1);
    }

    @media print {
        .message-citations__panel { grid-template-rows: 1fr; }

        /* Nothing to toggle on paper. */
        .message-citations__chevron { display: none; }
    }

    @media (prefers-reduced-motion: reduce) {
        .message-citations__panel,
        .message-citations__chevron { transition: none; }
    }
</style>
