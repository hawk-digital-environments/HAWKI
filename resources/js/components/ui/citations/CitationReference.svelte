<!--
  @component The small inline badge a citation renders as inside the message
  text (e.g. "1") — the number variant of the `citations` family, used for
  compact references within body text while the source titles are shown as
  `Citation` chips below. Rendered by `ExtendedLinkNode` for links whose href
  starts with the citation anchor prefix — normal consumers don't place this
  directly, it comes from `injectCitationsIntoMarkdown` markers inside the
  markdown body:

  ```svelte
  <CitationReference citation={citationIdFromAnchorId(href) ?? ''} title={title}>
      {@render linkContent()}
  </CitationReference>
  ```

  Clicking the chip asks the shared `CitationContext` (provided by an
  ancestor `CitationRoot`) to open the — initially collapsed — source list
  and to focus, scroll to and flash the matching `Citation` chip in the
  `CitationList`, using the `identifier` both share.
  The chip's accessible name is "Source N: domain" (from `title`, the source
  URL) rather than the bare number it shows. If no
  `CitationRoot` is present in the tree — e.g. the message is rendered
  without a citations root — the click shows an error toast instead of
  throwing, since this component may be reused in a context where citations
  aren't wired up.
-->
<script lang="ts">
    import type {Snippet} from 'svelte';
    import type {EnrichedUrlCitation} from '$lib/components/ui/citations/types.js';
    import {type CitationContext, useCitationContext} from '$lib/components/ui/citations/CitationContext.js';
    import Link from '$lib/components/util/link/Link.svelte';
    import {useToastContext} from '$lib/components/ui/toast/ToastContext.svelte.js';
    import {citationAnchorId} from '$plugins/core/modules/chat/components/message/injectCitationsIntoMarkdown.js';
    import {useTranslator} from '$lib/app/hooks/useTranslator.svelte.js';

    // svelte-ignore non_reactive_update
    let citationContext: CitationContext | null = null;
    try {
        citationContext = useCitationContext();
    } catch {
    }

    const toastContext = useToastContext();
    const {__} = useTranslator();

    interface Props {
        /** The cited identifier, or the full `EnrichedUrlCitation` (only `.identifier` is used) — whichever the caller has on hand. */
        citation: string | EnrichedUrlCitation;
        /** Native `title` attribute shown on hover, typically the source URL. */
        title?: string;
        /** The citation number as shown in the chip, used for the accessible name ("Source 1: …"). */
        number?: string;
        /** The chip's visible content, e.g. the citation number "1". */
        children: Snippet;
    }

    const {citation, title, number = '', children}: Props = $props();

    const identifier = $derived.by(() => {
        if (typeof citation === 'string') {
            return citation;
        }
        return citation.identifier;
    });

    // The chip only knows the identifier; the source URL arrives as the link title.
    const sourceUrl = $derived(typeof citation === 'string' ? title : citation.url);
    const domain = $derived.by(() => {
        if (!sourceUrl) return '';
        try {
            return new URL(sourceUrl).hostname.replace(/^www\./, '');
        } catch {
            return sourceUrl;
        }
    });
    const label = $derived(
        domain
            ? __('chat.message.citationReference.label', {number, domain})
            : __('chat.message.citationReference.labelNoDomain', {number})
    );

    function handleClick(event: MouseEvent) {
        event.preventDefault();
        if (!citationContext) {
            toastContext.error(__('chat.message.citationReference.contextError'));
            return;
        }
        if (citationContext) {
            citationContext.focusCitation(identifier);
        }
    }
</script>

<Link class="citation-reference" href={citationAnchorId(identifier)} title={title} aria-label={label} onclick={handleClick}>
    {@render children?.()}
</Link>

<style>
    /* A compact badge — the number variant of the citations family. Centred
       on the line of text it sits in, like an inline mark: raised like a
       superscript it rode above the words and stretched the line. Neutral
       like the text around it; the shape is the signal. */
    :global(a.citation-reference) {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        vertical-align: middle;
        min-width: var(--space-5);
        height: var(--space-5);
        margin-inline-start: var(--space-0_5);
        padding-inline: var(--space-1);
        border-radius: var(--corner-full);
        background-color: var(--color-surface-light);
        color: inherit;
        font-size: var(--font-size-xxs);
        font-weight: var(--font-weight-semibold);
        line-height: 1;
        font-variant-numeric: tabular-nums;
        text-decoration: none;
        cursor: pointer;
        transition: background-color var(--duration-fast) var(--easing-out);

        &:hover {
            background-color: var(--color-hover);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        :global(a.citation-reference) { transition: none; }
    }
</style>
