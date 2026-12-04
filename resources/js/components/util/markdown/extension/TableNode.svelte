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
  reuses the package's code-block copy affordance (`.code-action-btn`, its
  SVGs and labels), so it matches the math and code-block copy buttons; it
  sits in a slim action strip above the table's own `.table-scroll` scroller,
  so it never overlaps table content or scrolls away on wide tables.
-->
<script lang="ts">
    import type {SvelteRenderableNode, SvelteRenderContext} from 'markstream-svelte';
    import {renderMarkdownNodeToHtml, useSafeI18n} from 'markstream-svelte';
    import {onDestroy} from 'svelte';
    import {useMarkdownSource} from '$lib/components/util/markdown/extension/markdownSource.js';
    import {copyTextToClipboard} from '$lib/utils/clipboard.js';

    const {t} = useSafeI18n();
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

    let copied = $state(false);
    let resetTimer: ReturnType<typeof setTimeout> | undefined;

    const label = $derived(copied ? t('common.copied') : t('common.copy'));

    onDestroy(() => clearTimeout(resetTimer));

    async function copyTable() {
        // Package semantics: the check swap happens after the attempt.
        await copyTextToClipboard(tableSource);
        copied = true;
        clearTimeout(resetTimer);
        resetTimer = setTimeout(() => (copied = false), 1000);
    }
</script>

<div class="table-node">
    <!-- Always rendered (empty while the table is still streaming in) so the
         layout never jumps when the button appears. -->
    <div class="table-actions">
        {#if canCopy}
            <button
                type="button"
                class="code-action-btn"
                class:copied
                onclick={copyTable}
                aria-label={label}
                title={label}
            >
                {#if copied}
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 6L9 17l-5-5"/></svg>
                {:else}
                    <svg viewBox="0 0 24 24" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></g></svg>
                {/if}
            </button>
        {/if}
    </div>
    <div class="table-scroll">
        {@html html}
    </div>
</div>

<style>
    /* Slim right-aligned strip reserving the button's space above the table. */
    .table-actions {
        display: flex;
        justify-content: flex-end;
        height: 1.5rem;
        margin-bottom: 0.25rem;
    }

    /* Own scroller so the copy button stays pinned on wide tables. */
    .table-scroll {
        overflow-x: auto;
    }

    /* Only the hover reveal is ours; the look comes from the shared code-action-btn rules. */
    .table-actions .code-action-btn {
        opacity: 0;
    }

    .table-node:hover .code-action-btn,
    .table-actions .code-action-btn:focus-visible,
    .table-actions .code-action-btn.copied {
        opacity: 1;
    }
</style>
