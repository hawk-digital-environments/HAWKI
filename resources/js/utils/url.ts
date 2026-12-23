/**
 * The host a link is shown under: its hostname without a leading `www.`.
 * Whatever is not an absolute URL — a relative path, or an empty string — is
 * handed back unchanged.
 *
 * @example
 * hostnameWithoutWww('https://www.example.com/page'); // 'example.com'
 */
export function hostnameWithoutWww(url: string): string {
    try {
        return new URL(url).hostname.replace(/^www\./, '');
    } catch {
        return url;
    }
}
