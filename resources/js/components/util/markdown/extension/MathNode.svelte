<!--
  @component markstream-svelte custom component for `math_block` nodes. Wraps
  the package's own MathBlockNode, so rendering (KaTeX worker, fallbacks,
  MathML for screen readers) stays exactly as-is, and adds a hover-reveal
  button that copies the raw LaTeX source. Restores the copy affordance the
  legacy renderer had — the old `.math` / `dataset.rawmath` code never matched
  markstream's DOM and was removed; this is its markstream-native replacement.

  The button reuses the package's code-block copy affordance
  (`.code-action-btn` class, its SVGs and labels), so the math, table and
  code-block copy buttons all look and behave the same.
-->
<script lang="ts">
    import type {SvelteRenderableNode, SvelteRenderContext} from 'markstream-svelte';
    import {MathBlockNode, useSafeI18n} from 'markstream-svelte';
    import {onDestroy} from 'svelte';
    import {copyTextToClipboard} from '$lib/utils/clipboard.js';

    const {t} = useSafeI18n();

    interface Props {
        /** The parsed math node; `raw` / `content` / `markup` hold the LaTeX source. */
        node: SvelteRenderableNode;
        /** Render context, accepted for signature parity with the other extensions. */
        context?: SvelteRenderContext;
        /** Position key, accepted for signature parity with the other extensions. */
        indexKey?: string | number;
    }

    const {node}: Props = $props();

    // Same source derivation as the package's MathBlockNode: the LaTeX text
    // is not kept in the rendered DOM, so read it from the parsed node.
    const rawLatex = $derived(String((node as any)?.raw ?? (node as any)?.content ?? (node as any)?.markup ?? ''));

    let copied = $state(false);
    let resetTimer: ReturnType<typeof setTimeout> | undefined;

    const label = $derived(copied ? t('common.copied') : t('common.copy'));

    onDestroy(() => clearTimeout(resetTimer));

    async function copyLatex() {
        // Package semantics: the check swap happens after the attempt.
        await copyTextToClipboard(rawLatex);
        copied = true;
        clearTimeout(resetTimer);
        resetTimer = setTimeout(() => (copied = false), 1000);
    }
</script>

<div class="math-node">
    <MathBlockNode {node} />
    <button
        type="button"
        class="code-action-btn"
        class:copied
        onclick={copyLatex}
        aria-label={label}
        title={label}
    >
        {#if copied}
            <svg viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 6L9 17l-5-5"/></svg>
        {:else}
            <svg viewBox="0 0 24 24" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></g></svg>
        {/if}
    </button>
</div>

<style>
    .math-node {
        position: relative;
    }

    /* Only placement and hover reveal are ours; the look comes from the shared code-action-btn rules. */
    .math-node .code-action-btn {
        position: absolute;
        top: 0.25rem;
        right: 0.25rem;
        z-index: 1;

        opacity: 0;
    }

    .math-node:hover .code-action-btn,
    .math-node .code-action-btn:focus-visible,
    .math-node .code-action-btn.copied {
        opacity: 1;
    }
</style>
