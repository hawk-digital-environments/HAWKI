<!--
  @component markstream-svelte custom component for `math_block` nodes. Wraps
  the package's own MathBlockNode, so rendering (KaTeX worker, fallbacks,
  MathML for screen readers) stays exactly as-is, and adds a hover-reveal
  button that copies the raw LaTeX source. Restores the copy affordance the
  legacy renderer had — the old `.math` / `dataset.rawmath` code never matched
  markstream's DOM and was removed; this is its markstream-native replacement.

  The button is the shared `CopyActionButton` (package code-block look,
  clipboard fallback, copied-state feedback), so the math, table and
  code-block copy buttons all look and behave the same.
-->
<script lang="ts">
    import type {SvelteRenderableNode, SvelteRenderContext} from 'markstream-svelte';
    import {MathBlockNode} from 'markstream-svelte';
    import CopyActionButton from '$lib/components/util/markdown/extension/CopyActionButton.svelte';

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
</script>

<div class="math-node">
    <MathBlockNode {node} />
    <CopyActionButton source={rawLatex}/>
</div>

<style>
    .math-node {
        position: relative;
    }

    /* Placement and hover reveal are ours (the button renders inside the
       shared CopyActionButton, hence :global); the look comes from the
       shared code-action-btn rules. */
    .math-node :global(.code-action-btn) {
        position: absolute;
        top: var(--space-1);
        right: var(--space-1);
        z-index: 1;

        opacity: 0;
    }

    .math-node:hover :global(.code-action-btn),
    .math-node :global(.code-action-btn:focus-visible),
    .math-node :global(.code-action-btn.copied) {
        opacity: 1;
    }
</style>
