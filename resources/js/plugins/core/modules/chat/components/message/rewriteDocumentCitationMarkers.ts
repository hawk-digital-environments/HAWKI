import type {EnrichedUrlCitation, UrlCitation} from '$lib/components/ui/citations/types.js';
import {CITATION_ANCHOR_PREFIX} from '$plugins/core/modules/chat/components/message/injectCitationsIntoMarkdown.js';

/**
 * Inline document-reference markers the knowledge-tool prompt asks the model
 * to emit: `[[document name.pdf]]`, where the name is taken verbatim from the
 * RAG tool result's `documents` list. {@link rewriteDocumentCitationMarkers}
 * resolves them against the message's document citations; anything the
 * renderer cannot resolve degrades to plain `[name]` text.
 */
const DOCUMENT_MARKER_REGEX = /\[\[([^\[\]]+)\]\]/g;

/**
 * The shape of a citeId marker: `[[D1]]` (ids recorded before run tags
 * existed) and `[[Q7KMD1]]` (a run tag of up to four characters). It is
 * never shell or TOML syntax — `[[ -f x ]]` has spaces, `[[package]]` has no
 * `D<digits>` tail — so such markers are rewritten even in a message that
 * carries no document citation at all.
 */
const CITE_ID_MARKER_SOURCE = '\\[\\[([0-9A-Z]{0,6}D\\d+)\\]\\]';
const CITE_ID_MARKER_REGEX = new RegExp(CITE_ID_MARKER_SOURCE, 'gi');
const CITE_ID_SHAPE_REGEX = new RegExp(`^${CITE_ID_MARKER_SOURCE}$`, 'i');

/**
 * A citeId the model wrote without its brackets — as a bare word ("the form
 * 75RHD2") or inside backticks. Only tagged ids qualify: a random tag cannot
 * be ordinary text, whereas a bare `D1` could. The leading boundary is
 * captured, not looked behind, so a match never swallows the character
 * before the id.
 */
const BARE_CITE_ID_SOURCE = '(^|[^\\w])([0-9A-Z]{1,6}D\\d+)(?![\\w])';
const BARE_CITE_ID_REGEX = new RegExp(BARE_CITE_ID_SOURCE, 'gi');
const TAGGED_CITE_ID_SHAPE_REGEX = /^[0-9A-Z]{1,6}D\d+$/i;
const ANY_CITATION_REGEX = new RegExp(`\\[\\[|${BARE_CITE_ID_SOURCE}`, 'i');

/**
 * Code segments the marker rewrite must never touch: fenced blocks (``` or
 * ~~~, an unterminated fence protects the rest of the string) and inline
 * backtick spans. Bash conditionals (`[[ -f "$x" ]]`) and TOML array-of-table
 * headers (`[[package]]`) are content, not citations — rewriting them would
 * change the code's meaning.
 */
const CODE_SEGMENT_REGEX =
    /(```[\s\S]*?(?:```|$))|(~~~[\s\S]*?(?:~~~|$))|(``[^`]*``|`[^`\n]*`)/g;

/** Returned by a marker's replacement to drop it together with the whitespace before it. */
const STRIP: unique symbol = Symbol('strip');

/** Returned by a marker's replacement to leave the marker exactly as written. */
const KEEP: unique symbol = Symbol('keep');

type MarkerReplacement = string | typeof STRIP | typeof KEEP;

/**
 * Normalizes a document name for marker/chip matching: trims, collapses
 * whitespace, folds case. Both sides (the marker name from the tool result's
 * `documents` list and the chip title) are canonicalised to the attachment
 * name server-side, so a plain equality up to trivial variance suffices —
 * anything else degrades to a plain `[name]` instead of risking a
 * wrong-source link. (A fuzzy-similarity tier for garbled names was
 * deliberately left out while the citeId contract is validated live; the
 * citeId makes the model echo a short token instead of copying a long name,
 * which is the failure the fuzzy tier would paper over.)
 */
export function normalizeDocumentName(name: string): string {
    return name
        .trim()
        .replace(/\s+/g, ' ')
        .toLowerCase();
}

/**
 * The document citations a message can be matched by citeId: knowledge-base
 * sources that carry one. Web citations and citeId-less documents are left
 * out — only a citeId can travel between messages.
 */
export function documentCitationsOf(citations: ReadonlyArray<UrlCitation> | undefined): Array<UrlCitation> {
    return (citations ?? []).filter(
        citation => citation.document === true && typeof citation.citeId === 'string' && citation.citeId.trim() !== ''
    );
}

/**
 * Rewrites `[[document name]]` / `[[D1]]` markers into the same numbered
 * citation chips the provider-citation path uses (`[N](#citation-<identifier>)`,
 * rendered by `ExtendedLinkNode.svelte`, scrolling to the matching `Citation`
 * chip).
 *
 * The rewrite only runs for knowledge answers — messages that carry at least
 * one document citation (`document === true`) — plus, in any message,
 * citeId-shaped markers: a citeId the message cannot explain is stale (copied
 * from an earlier answer) or invented, and is dropped rather than shown. Other
 * `[[…]]` tokens in plain chat or other models' code pass through
 * byte-identical; during a live stream the citations array is still empty, so
 * name markers show raw until the stream completes while citeId markers stay
 * hidden until they resolve into chips.
 *
 * Markers resolve against the message's document citations in two tiers,
 * most reliable first:
 *
 * 1. **citeId** — the run-stable `<tag>D1`, `<tag>D2`, … handle the knowledge
 *    tool injects into its result's `documents` list; the model just echoes it.
 * 2. **exact name** — normalized title equality, the pre-citeId contract;
 *    still what older recorded messages carry.
 *
 * A name claimed by more than one document citation is ambiguous and left
 * unresolved: the model cannot distinguish duplicate attachment names
 * either, so those markers degrade rather than risk linking to a guessed
 * chip. Chip numbers follow the citation's index in `citations`, the same
 * array the source chips render, keeping document chips, web-source chips and
 * source chips consistent. Unmatched name markers degrade to plain `[name]`;
 * unmatched citeId markers are dropped.
 *
 * The two malformed forms the model produces instead of a marker are caught
 * as well, whenever the message's citations explain the id: a bare citeId in
 * prose ("the form 75RHD2") and an inline code span holding nothing but a
 * citeId (`` `75RHD2` ``). Both become chips. Fenced code and any other
 * inline code stay untouched, and an id nothing explains is left as written.
 *
 * Markers inside fenced code blocks or inline code spans are never rewritten
 * — code is content, not citation syntax.
 *
 * Run AFTER `injectCitationsIntoMarkdown`: that function places its markers
 * by offsets into the original string, so it must see the unmodified input.
 * Provider citations (offset ranges) are untouched — this pass only consumes
 * `[[…]]` tokens outside code, which provider messages do not contain.
 */
export function rewriteDocumentCitationMarkers(
    markdown: string,
    citations: Array<EnrichedUrlCitation>
): string {
    return rewriteMarkers(markdown, citations, (citation, index) =>
        `[${index + 1}](${CITATION_ANCHOR_PREFIX}${citation.identifier})`
    );
}

/**
 * The same resolution for plain-text rendering (the conversation export),
 * where a chip has no source chip to scroll to: a resolved marker becomes its
 * document's name in brackets, everything else degrades exactly as
 * {@link rewriteDocumentCitationMarkers} degrades it.
 */
export function rewriteDocumentCitationMarkersForText(
    markdown: string,
    citations: ReadonlyArray<UrlCitation>,
    earlierDocumentCitations: ReadonlyArray<UrlCitation>
): string {
    const all = [
        ...citations,
        ...carryOverDocumentCitations(markdown, citations, earlierDocumentCitations, () => '')
    ];

    return rewriteMarkers(markdown, all, citation => {
        const title = citation.title?.trim() ?? '';

        return title === '' ? STRIP : `[${title}]`;
    });
}

/**
 * The document citations an answer needs beyond its own: one for each
 * citeId its own citations cannot explain but earlier answers of the
 * conversation can — whether the model wrote it as a marker, bare or in
 * backticks. The knowledge tool scopes citeIds to one run, so an answer that
 * repeats an earlier answer's citeId — typically one that made no tool call
 * of its own — arrives without the citation that explains it; this restores
 * it, source chip included.
 *
 * A citeId resolves only when every earlier citation carrying it names the
 * same document: run tags are random, but ids recorded before them were
 * reused per turn, and a marker that could mean two documents must not link
 * to either. The returned citations get empty `ranges` — the offsets belong
 * to another message — and a fresh identifier from `makeIdentifier`.
 *
 * `markdown` is scanned the way the rewrite scans it: prose and inline code
 * for markers, bare ids and backticked ids, never fenced code. A marker the
 * renderer leaves alone gets no source chip.
 */
export function carryOverDocumentCitations(
    markdown: string,
    citations: ReadonlyArray<UrlCitation>,
    earlierDocumentCitations: ReadonlyArray<UrlCitation>,
    makeIdentifier: () => string
): Array<EnrichedUrlCitation> {
    if (earlierDocumentCitations.length === 0 || !ANY_CITATION_REGEX.test(markdown)) {
        return [];
    }

    const explained = new Set(
        citations.flatMap(citation =>
            citation.document === true && citation.citeId ? [normalizeDocumentName(citation.citeId)] : []
        )
    );
    const earlierByCiteId = new Map<string, Array<UrlCitation>>();

    for (const citation of earlierDocumentCitations) {
        if (typeof citation.citeId !== 'string' || citation.citeId.trim() === '') {
            continue;
        }

        const key = normalizeDocumentName(citation.citeId);
        const group = earlierByCiteId.get(key);

        if (group) {
            group.push(citation);
        } else {
            earlierByCiteId.set(key, [citation]);
        }
    }

    const requested = new Set<string>();
    const request = (token: string) => requested.add(normalizeDocumentName(token.trim()));

    rewriteOutsideCode(
        markdown,
        prose => {
            for (const match of prose.matchAll(CITE_ID_MARKER_REGEX)) {
                request(match[1]);
            }
            for (const match of prose.matchAll(BARE_CITE_ID_REGEX)) {
                request(match[2]);
            }

            return prose;
        },
        inlineCode => {
            request(inlineCode.replace(/`+/g, ''));

            return undefined;
        }
    );

    const carried: Array<EnrichedUrlCitation> = [];

    for (const key of requested) {
        const candidates = explained.has(key) ? [] : earlierByCiteId.get(key) ?? [];
        const document = candidates[0];
        const documents = new Set(candidates.map(candidate => normalizeDocumentName(candidate.title ?? '')));

        if (document !== undefined && documents.size === 1 && !documents.has('')) {
            carried.push({...document, ranges: [], identifier: makeIdentifier()});
        }
    }

    return carried;
}

function rewriteMarkers<T extends UrlCitation>(
    markdown: string,
    citations: ReadonlyArray<T>,
    renderResolved: (citation: T, index: number) => MarkerReplacement
): string {
    const isKnowledgeAnswer = citations.some(citation => citation.document === true);

    // Without a marker or a bare tagged id there is nothing that could be a
    // citation. Any other `[[…]]` the text contains (other models' code,
    // plain chat) passes through untouched either way.
    if (!ANY_CITATION_REGEX.test(markdown)) {
        return markdown;
    }

    const {resolve, resolveTagged} = createDocumentMarkerResolver(citations);

    // A tagged id the citations explain, rendered — `undefined` when the
    // token is not one, i.e. ordinary text that happens to look like one.
    const renderTagged = (token: string): string | undefined => {
        const index = resolveTagged(token);

        if (index === undefined) {
            return undefined;
        }

        const rendered = renderResolved(citations[index], index);

        return rendered === KEEP ? undefined : rendered === STRIP ? '' : rendered;
    };

    return rewriteOutsideCode(
        markdown,
        prose => replaceBareCiteIds(
            replaceDocumentMarkers(prose, name => {
                const index = resolve(name);

                if (index !== undefined) {
                    return renderResolved(citations[index], index);
                }
                if (CITE_ID_SHAPE_REGEX.test(`[[${name}]]`)) {
                    // Stale or invented: a citeId nothing explains carries no meaning.
                    return STRIP;
                }

                return isKnowledgeAnswer ? `[${name}]` : KEEP;
            }),
            renderTagged
        ),
        inlineCode => renderTagged(inlineCode.replace(/`+/g, ''))
    );
}

/**
 * Resolves a marker's inner text to the index of the citation it names — by
 * citeId first, then by exact normalized name. Names or citeIds claimed by
 * more than one document citation resolve to nothing. {@link resolveTagged}
 * is the narrower lookup for ids written without brackets: tagged ids only.
 */
function createDocumentMarkerResolver(citations: ReadonlyArray<UrlCitation>): {
    resolve: (rawName: string) => number | undefined;
    resolveTagged: (token: string) => number | undefined;
} {
    const documentIndexByName = new Map<string, number>();
    const documentIndexByCiteId = new Map<string, number>();
    const ambiguousNames = new Set<string>();
    const ambiguousCiteIds = new Set<string>();

    citations.forEach((citation, index) => {
        if (citation.document !== true) {
            return;
        }

        const nameKey = normalizeDocumentName(citation.title ?? '');
        if (nameKey !== '') {
            if (documentIndexByName.has(nameKey)) {
                // Two attachments share the name — a marker cannot say which
                // chip is meant, so it must not link to either.
                ambiguousNames.add(nameKey);
            } else {
                documentIndexByName.set(nameKey, index);
            }
        }

        if (typeof citation.citeId === 'string' && citation.citeId.trim() !== '') {
            const citeKey = normalizeDocumentName(citation.citeId);
            if (documentIndexByCiteId.has(citeKey)) {
                ambiguousCiteIds.add(citeKey);
            } else {
                documentIndexByCiteId.set(citeKey, index);
            }
        }
    });
    for (const key of ambiguousNames) {
        documentIndexByName.delete(key);
    }
    for (const key of ambiguousCiteIds) {
        documentIndexByCiteId.delete(key);
    }

    const taggedIndexByCiteId = new Map(
        [...documentIndexByCiteId].filter(([key]) => TAGGED_CITE_ID_SHAPE_REGEX.test(key))
    );

    return {
        resolve: rawName => {
            const normalized = normalizeDocumentName(String(rawName).trim());

            return documentIndexByCiteId.get(normalized)
                ?? documentIndexByName.get(normalized);
        },
        resolveTagged: token => taggedIndexByCiteId.get(normalizeDocumentName(token))
    };
}

/**
 * Runs `rewriteProse` over every stretch of `markdown` outside code segments
 * and copies the code segments verbatim — except that `rewriteInlineCode`,
 * when given, may replace an inline code span; it returns `undefined` to keep
 * the span. Fenced blocks are never offered.
 */
function rewriteOutsideCode(
    markdown: string,
    rewriteProse: (prose: string) => string,
    rewriteInlineCode?: (code: string) => string | undefined
): string {
    let result = '';
    let lastCopied = 0;
    for (const match of markdown.matchAll(CODE_SEGMENT_REGEX)) {
        result += rewriteProse(markdown.slice(lastCopied, match.index));
        const rewritten = match[3] === undefined ? undefined : rewriteInlineCode?.(match[3]);
        result += rewritten ?? match[0];
        lastCopied = match.index + match[0].length;
    }

    return result + rewriteProse(markdown.slice(lastCopied));
}

/**
 * Rewrites the bracket-less citeIds of `prose` (see
 * {@link BARE_CITE_ID_REGEX}); a token `render` does not know stays as written.
 */
function replaceBareCiteIds(
    prose: string,
    render: (token: string) => string | undefined
): string {
    return prose.replace(BARE_CITE_ID_REGEX, (match, before: string, token: string) => {
        const rendered = render(token);

        return rendered === undefined ? match : before + rendered;
    });
}

function replaceDocumentMarkers(
    prose: string,
    replace: (name: string) => MarkerReplacement
): string {
    let result = '';
    let lastCopied = 0;
    for (const match of prose.matchAll(DOCUMENT_MARKER_REGEX)) {
        result += prose.slice(lastCopied, match.index);
        const replacement = replace(String(match[1]).trim());

        if (replacement === STRIP) {
            // "schedule [[D1]]:" becomes "schedule:", not "schedule :".
            result = result.replace(/[ \t]+$/, '');
        } else {
            result += replacement === KEEP ? match[0] : replacement;
        }
        lastCopied = match.index + match[0].length;
    }

    return result + prose.slice(lastCopied);
}
