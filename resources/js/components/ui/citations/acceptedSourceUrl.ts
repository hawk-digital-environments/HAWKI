/**
 * A citation source's destination, or `undefined` when it must not become
 * navigation: http(s) URLs, absolute or resolved against the page, as the
 * markdown renderer accepts links. Anything else — another scheme, a
 * malformed value — leaves the citation visible but inert.
 */
export function acceptedSourceUrl(url: string): string | undefined {
    if (url.trim() === '') {
        return undefined;
    }

    try {
        const base = typeof window === 'undefined' ? 'http://localhost/' : window.location.origin;
        const {protocol} = new URL(url, base);

        return protocol === 'http:' || protocol === 'https:' ? url : undefined;
    } catch {
        return undefined;
    }
}
