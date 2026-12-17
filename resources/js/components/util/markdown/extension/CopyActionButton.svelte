<!--
  @component Shared copy affordance for the markstream-svelte extension
  nodes: the package's code-block button look (`.code-action-btn` class, SVG
  pair, `common.copy`/`common.copied` labels) with HAWKI's clipboard
  fallback, copied-state check swap and reset timer in one place — so the
  math, table and artifact-card copy buttons stay identical by construction
  instead of by copy-paste.

  Only the button itself; placement and hover-reveal stay with the parent
  (scoped `:global(.code-action-btn)` selectors), because what triggers the
  reveal differs per node — the formula block, the whole table, or nothing
  (the artifact card's header buttons are always visible).

  The "Copied" feedback swaps the icon and label; the label swap also rides
  on a visually-hidden polite live region, so the confirmation is announced
  to screen readers instead of only shown.
-->
<script lang="ts">
    import {useSafeI18n} from 'markstream-svelte';
    import {onDestroy} from 'svelte';
    import {copyTextToClipboard} from '$lib/utils/clipboard.js';

    const {t} = useSafeI18n();

    interface Props {
        /** The text copied on click; reactive, read at click time. */
        source: string;
    }

    const {source}: Props = $props();

    let copied = $state(false);
    let resetTimer: ReturnType<typeof setTimeout> | undefined;

    const label = $derived(copied ? t('common.copied') : t('common.copy'));

    onDestroy(() => clearTimeout(resetTimer));

    async function copy() {
        // Package semantics: the check swap happens after the attempt.
        await copyTextToClipboard(source);
        copied = true;
        clearTimeout(resetTimer);
        resetTimer = setTimeout(() => (copied = false), 1000);
    }
</script>

<button
    type="button"
    class="code-action-btn"
    class:copied
    onclick={copy}
    aria-label={label}
    title={label}
>
    {#if copied}
        <svg viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 6L9 17l-5-5"/></svg>
    {:else}
        <svg viewBox="0 0 24 24" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></g></svg>
    {/if}
    <!-- Always present (empty while idle) so the announcement rides on a
         content change in an existing live region — the most reliably
         announced shape — and the reset stays silent. -->
    <span class="u-sr-only" aria-live="polite">{copied ? t('common.copied') : ''}</span>
</button>
