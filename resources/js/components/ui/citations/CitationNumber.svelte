<!--
  @component The quiet number pill that ties a source to its inline reference
  badge: the number on a `Citation` chip and the source count on the
  `CitationList` trigger. Neutral like the chip it sits on; the inline badges
  (`CitationReference`) are links and carry the same neutral look.

  @example
  ```svelte
  <CitationNumber value={2} />
  ```
-->
<script lang="ts">
    interface Props {
        /** The number shown: a source's 1-based index, or a count of sources. */
        value: number;
    }

    const {value}: Props = $props();
</script>

<span class="citation-number">{value}</span>

<style>
    .citation-number {
        display: inline-flex;
        flex: none;
        align-items: center;
        justify-content: center;
        min-width: var(--space-4);
        height: var(--space-4);
        padding-inline: var(--space-0_5);
        border-radius: var(--corner-full);
        background-color: var(--color-surface-light);
        color: var(--color-text-muted);
        font-size: var(--font-size-xxs);
        font-weight: var(--font-weight-semibold);
        line-height: 1;
        font-variant-numeric: tabular-nums;
    }
</style>
