import {getContext, setContext} from 'svelte';

const key = Symbol('markdown-source');

/**
 * Provides the raw markdown source of the nearest `Markdown` component.
 * Called by `Markdown.svelte`; read by the custom `TableNode`.
 */
export function provideMarkdownSource(read: () => string): void {
    setContext(key, read);
}

/**
 * Reads the source provided by the nearest `Markdown` component ('' when
 * none is set) — the exact string the renderer parses, so source-map line
 * numbers address it directly.
 */
export function useMarkdownSource(): () => string {
    return getContext<(() => string) | undefined>(key) ?? (() => '');
}
