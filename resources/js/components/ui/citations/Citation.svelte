<!--
  @component A single source of an AI message as a compact chip — its number,
  a source icon (favicon or file icon) in a small circle, and the source
  title truncated with an ellipsis — listed in the `CitationList` below the
  message.

  A source with an accepted URL (`acceptedSourceUrl`) is a link: web pages
  open in a new tab, documents download; its role is `doc-noteref` and its
  accessible name "Source N: title". A source without one — a document that
  has no local file, or a rejected URL — renders the same chip as an inert
  span: visible, not in the tab order, never disguised as a link. The icon is
  decorative.

  Must be rendered inside a `CitationRoot` — it calls `useCitationContext()`
  directly (no try/catch), so it throws if no ancestor `CitationRoot` created
  one. On mount it registers a listener on that shared context for its own
  `citation.identifier`: when a matching `CitationReference` badge (rendered
  inline in the message markdown) is clicked — which opens the collapsed
  `CitationList` first — this chip takes focus, scrolls itself into view and
  flashes. The chip carries the DOM id the badge's href points to.

  Anatomy and link behaviour follow the Citation component of Meta's Astryx
  design system (MIT).

  Usage (see `MessageBody.svelte`):

  ```svelte
  <CitationRoot>
      <Markdown message={message} />
      <CitationList count={citations.length}>
          {#each citations as citation, index (citation.identifier)}
              <Citation citation={citation} number={index + 1} />
          {/each}
      </CitationList>
  </CitationRoot>
  ```
-->
<script lang="ts">
    import {onMount, tick} from 'svelte';
    import type {EnrichedUrlCitation} from '$lib/components/ui/citations/types.js';
    import Link from '$lib/components/util/link/Link.svelte';
    import UrlPreviewTooltip from '$lib/components/ui/tooltip/UrlPreviewTooltip.svelte';
    import CitationChip from '$lib/components/ui/citations/CitationChip.svelte';
    import CitationNumber from '$lib/components/ui/citations/CitationNumber.svelte';
    import {acceptedSourceUrl} from '$lib/components/ui/citations/acceptedSourceUrl.js';
    import {useCitationContext} from '$lib/components/ui/citations/CitationContext.js';
    import {citationElementId} from '$plugins/core/modules/chat/components/message/injectCitationsIntoMarkdown.js';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';
    import FileAttachmentIcon from '$lib/components/ui/icons/iconset/FileAttachmentIcon.svelte';
    import Link01Icon from '$lib/components/ui/icons/iconset/Link01Icon.svelte';
    import {useReducedMotion} from '$lib/utils/transitions/reducedMotion.svelte.js';

    const citationContext = useCitationContext();
    const reducedMotion = useReducedMotion();
    const {__} = useTranslator();

    interface Props {
        /** The citation to display. */
        citation: EnrichedUrlCitation;
        /** The 1-based source number, matching the inline citation badges. */
        number: number;
    }

    const {citation, number}: Props = $props();

    const isDocument = $derived(citation.document === true);
    const title = $derived(citation.title?.trim() || null);
    /** The source's accepted destination; without one the chip stays visible but inert. */
    const href = $derived(typeof citation.url === 'string' ? acceptedSourceUrl(citation.url) : undefined);
    const elementId = $derived(citationElementId(citation.identifier));
    const text = $derived(title ?? (isDocument ? __('chat.message.document') : domain(citation.url)));
    const accessibleName = $derived(__('chat.message.citationReference.label', {number: String(number), domain: text}));

    function domain(url: string): string {
        try {
            return new URL(url).hostname.replace(/^www\./, '');
        } catch {
            return url;
        }
    }

    onMount(() => {
        return citationContext.onFocusCitation(citation.identifier, () => {
            // The click may just have opened the sources section: focus and
            // scroll only once that change has reached the DOM.
            void tick().then(highlight);
        });
    });

    function highlight(): void {
        const chip = document.getElementById(elementId);
        if (!chip) return;

        chip.focus({preventScroll: true});
        chip.scrollIntoView({behavior: reducedMotion.current ? 'auto' : 'smooth', block: 'center'});
        if (reducedMotion.current) return;

        // Restart the flash animation if it is already running
        chip.classList.remove('citation-flash');
        void chip.offsetWidth;
        chip.classList.add('citation-flash');
        chip.addEventListener('animationend', () => chip.classList.remove('citation-flash'), {once: true});
    }
</script>

{#snippet numberBadge()}
    <CitationNumber value={number} />
{/snippet}

{#if href === undefined}
    <CitationChip
        tag="span"
        class="citation"
        id={elementId}
        role="group"
        tabindex={-1}
        aria-label={accessibleName}
        title={citation.title ?? undefined}
        label={text}
    >
        {#snippet leading()}
            {@render numberBadge()}
        {/snippet}
        {#snippet icon()}
            {#if isDocument}<FileAttachmentIcon size={12} />{:else}<Link01Icon size={12} />{/if}
        {/snippet}
    </CitationChip>
{:else if isDocument}
    <Link href={href} download title={citation.title ?? ''}>
        {#snippet child({props, hints})}
            <CitationChip tag="a" {...props} class="citation" id={elementId} role="doc-noteref" aria-label={accessibleName} label={text}>
                {#snippet leading()}
                    {@render numberBadge()}
                {/snippet}
                {#snippet icon()}
                    <FileAttachmentIcon size={12} />
                {/snippet}
                {#snippet trailing()}
                    {@render hints()}
                {/snippet}
            </CitationChip>
        {/snippet}
    </Link>
{:else}
    <UrlPreviewTooltip url={href}>
        {#snippet children({props})}
            <Link href={href} target="_blank" title={citation.url}>
                {#snippet child({props: linkProps, favicon, hints})}
                    <CitationChip
                        tag="a"
                        {...props}
                        {...linkProps}
                        class="citation"
                        id={elementId}
                        role="doc-noteref"
                        aria-label={accessibleName}
                        label={text}
                    >
                        {#snippet leading()}
                            {@render numberBadge()}
                        {/snippet}
                        {#snippet icon()}
                            {@render favicon()}
                        {/snippet}
                        {#snippet trailing()}
                            {@render hints()}
                        {/snippet}
                    </CitationChip>
                {/snippet}
            </Link>
        {/snippet}
    </UrlPreviewTooltip>
{/if}

<style>
    /* The chip root is `CitationChip`'s element, hence the global class. The
       ring sits just inside the rounded chip: the source list clips at its
       edges, and the next chip is only a gap away. */
    :global(.citation.citation-flash) {
        animation: citation-flash 3s var(--easing-default, ease);
    }

    @keyframes citation-flash {
        0%,
        40% {
            outline: 2px solid var(--color-info);
            outline-offset: -2px;
            background-color: color-mix(in oklab, var(--color-info) 18%, var(--color-surface));
        }
        100% {
            outline: 0 solid transparent;
            background-color: var(--color-surface);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        :global(.citation.citation-flash) { animation: none; }
    }
</style>
