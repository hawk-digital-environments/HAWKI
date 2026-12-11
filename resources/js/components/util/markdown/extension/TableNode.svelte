<!--
  @component markstream-svelte custom component for `table` nodes. Renders the
  same HTML as the built-in TableNode (which has no component-level hooks for
  cells) and marks every header cell with `scope="col"`, so screen readers can
  relate body cells to their column headers. Markdown tables only ever have a
  single header row, so every `<th>` the renderer emits is a column header.

  Additionally renders a hover-reveal button that copies the table's original
  markdown source: a lossless slice of the raw message (provided via
  `markdownSource`) addressed by the node's `sourceMap`, which
  `Markdown.svelte` populates by parsing with `includeSourceMap`. The button
  is the shared `CopyActionButton`, so it matches the math and code-block
  copy buttons; it sits in a slim action strip above the table's own
  `.table-scroll` scroller, so it never overlaps table content or scrolls
  away on wide tables.
-->
<script lang="ts">
    import type {SvelteRenderableNode, SvelteRenderContext} from 'markstream-svelte';
    import {renderMarkdownNodeToHtml} from 'markstream-svelte';
    import {useMarkdownSource} from '$lib/components/util/markdown/extension/markdownSource.js';
    import CopyActionButton from '$lib/components/util/markdown/extension/CopyActionButton.svelte';

    const getSource = useMarkdownSource();

    interface Props {
        /** The parsed table node. */
        node: SvelteRenderableNode;
        /** Render context; supplies the HTML policy the built-in renderer uses. */
        context?: SvelteRenderContext;
    }

    const {node, context}: Props = $props();

    const html = $derived(
        renderMarkdownNodeToHtml(node, {
            cacheKey: context?.customId ? `markstream-svelte-${context.customId}` : 'markstream-svelte-node',
            customHtmlTags: context?.customHtmlTags,
            allowHtml: context?.allowHtml !== false,
            htmlPolicy: context?.htmlPolicy ?? 'safe'
        }).replace(/<th(?=[\s>])/g, '<th scope="col"')
    );

    // ── Copy affordance ───────────────────────────────────────────────────

    /** A table delimiter row (also in blockquote form): a line of only pipes, colons, dashes and whitespace. */
    const DELIMITER_ROW = /^[ \t>|:\r-]*-[ \t|:\r-]*$/m;

    const sourceMap = $derived((node as {sourceMap?: {startLine: number; endLine: number}}).sourceMap);

    // Source lines addressed by the node's source map; empty while the
    // table is still streaming in.
    const tableSource = $derived.by(() => {
        if (context?.final === false || (node as {loading?: boolean})?.loading === true) return '';
        const map = sourceMap;
        if (!map) return '';
        const start = Number(map.startLine);
        const end = Number(map.endLine);
        if (!Number.isInteger(start) || !Number.isInteger(end) || start < 0 || end <= start) return '';
        const slice = getSource()
            .split('\n')
            .slice(start, end)
            .join('\n');
        // Safety net: the slice must actually be a table.
        return DELIMITER_ROW.test(slice) ? slice : '';
    });

    const canCopy = $derived(tableSource !== '');
</script>

<div class="table-node">
    <!-- Always rendered (empty while the table is still streaming in) so the
         layout never jumps when the button appears. -->
    <div class="table-actions">
        {#if canCopy}
            <CopyActionButton source={tableSource}/>
        {/if}
    </div>
    <div class="table-scroll">
        {@html html}
    </div>
</div>

<style>
    /* Slim right-aligned strip reserving the button's space above the table;
       its height matches the code-action-btn size (Markdown.svelte). */
    .table-actions {
        display: flex;
        justify-content: flex-end;
        height: var(--space-6);
        margin-bottom: var(--space-1);
    }

    /* Own scroller so the copy button stays pinned on wide tables. */
    .table-scroll {
        overflow-x: auto;
    }

    /* Only the hover reveal is ours (the button renders inside the shared
       CopyActionButton, hence :global); the look comes from the shared
       code-action-btn rules. */
    .table-actions :global(.code-action-btn) {
        opacity: 0;
    }

    .table-node:hover :global(.code-action-btn),
    .table-actions :global(.code-action-btn:focus-visible),
    .table-actions :global(.code-action-btn.copied) {
        opacity: 1;
    }
</style>
