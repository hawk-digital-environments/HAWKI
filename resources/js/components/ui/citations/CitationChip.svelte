<!--
  @component The one pill of the `citations` family: a fully rounded chip with
  optional leading content, an optional source icon, a label that truncates
  with an ellipsis, and room after it for a count or a chevron.
  `Citation` renders it as the anchor — or inert span — of a source,
  `CitationList` as the button that opens the source list. Anatomy and link
  behaviour follow the Citation component of Meta's Astryx design system (MIT).

  @example
  ```svelte
  <CitationChip tag="a" href={url} target="_blank" rel="noopener noreferrer" label={title}>
      {#snippet icon()}
          <img src={favicon} alt="" />
      {/snippet}
  </CitationChip>
  ```
-->
<script module lang="ts">
    type TagElementMap = {
        span: HTMLSpanElement;
        a: HTMLAnchorElement;
        button: HTMLButtonElement;
    };

    type ChipTag = keyof TagElementMap;
</script>
<script lang="ts" generics="T extends ChipTag = 'span'">
    import type {Snippet} from 'svelte';
    import type {HTMLAttributes} from 'svelte/elements';
    import {mergeProps} from 'bits-ui';

    interface Props extends HTMLAttributes<TagElementMap[T]> {
        /** HTML element to render: an anchor for a linked source, a button for the section trigger. Defaults to `span`. */
        tag?: T;
        /** Content before the icon, e.g. the source number. */
        leading?: Snippet;
        /** The source icon; omit for none. */
        icon?: Snippet;
        /** The chip's label text. */
        label: string;
        /** Content after the label, e.g. a count or a chevron. */
        trailing?: Snippet;
    }

    const {tag = 'span' as T, leading, icon, label, trailing, ...restProps}: Props = $props();

    const elementProps: any = $derived(mergeProps(
        restProps,
        {
            class: 'citation-chip',
            ...(tag === 'button' ? {type: 'button'} : {})
        }
    ));
</script>

<svelte:element this={tag} {...elementProps}>
    {#if leading}
        {@render leading()}
    {/if}
    {#if icon}
        <span class="citation-chip__icon" aria-hidden="true">{@render icon()}</span>
    {/if}
    <span class="citation-chip__label">{label}</span>
    {#if trailing}
        {@render trailing()}
    {/if}
</svelte:element>

<style>
    .citation-chip {
        display: inline-flex;
        align-items: center;
        gap: var(--space-1_5);
        /* Centred on the line of text it sits in, with or without an icon. */
        vertical-align: middle;
        max-width: min(15em, 100%);
        min-width: 0;
        padding: var(--space-1) var(--space-2);
        border: var(--border);
        border-radius: var(--corner-full);
        background-color: var(--color-surface);
        color: var(--color-text-muted);
        font: inherit;
        font-size: var(--font-size-xs);
        font-weight: var(--font-weight-medium);
        line-height: var(--line-height-tight);
        text-decoration: none;
        white-space: nowrap;
        transition:
            background-color var(--duration-fast) var(--easing-out),
            color var(--duration-fast) var(--easing-out);
    }

    .citation-chip:is(a, button) { cursor: pointer; }

    @media (hover: hover) {
        .citation-chip:is(a, button):hover {
            background-color: var(--color-hover);
            color: var(--color-text);
        }
    }

    .citation-chip:focus-visible {
        outline: 2px solid var(--color-focus-ring);
        outline-offset: 2px;
    }

    .citation-chip__label {
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .citation-chip__icon {
        --favicon-size: var(--space-3);
        --favicon-gap: 0;

        display: inline-flex;
        flex: none;
        align-items: center;
        justify-content: center;
        width: var(--space-4);
        height: var(--space-4);
        color: var(--color-text-muted);
    }

    @media (prefers-reduced-motion: reduce) {
        .citation-chip { transition: none; }
    }
</style>
