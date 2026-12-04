/**
 * Own copy of markstream-svelte's `copyTextToClipboard` (not exported; its
 * `exports` map blocks deep imports). Keep in sync on upgrades; drop once
 * the package exports it. Falls back to a hidden textarea + `execCommand`
 * for contexts without the async clipboard API.
 */
export async function copyTextToClipboard(source: string): Promise<boolean> {
    try {
        if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(source);
            return true;
        }
    } catch {
        // Fall back to the textarea path below.
    }
    if (typeof document === 'undefined') return false;
    const textarea = document.createElement('textarea');
    textarea.value = source;
    textarea.setAttribute('readonly', 'true');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    textarea.style.pointerEvents = 'none';
    document.body.appendChild(textarea);
    textarea.select();
    try {
        document.execCommand('copy');
        return true;
    } catch {
        return false;
    } finally {
        textarea.remove();
    }
}
