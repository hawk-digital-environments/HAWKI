/**
 * Prefixes of a list that keep their array identity across rebuilds, for use
 * inside a `$derived`.
 *
 * WHY this exists: the chat store maps its whole `messages` array on every
 * stream packet, so a `$derived` that rebuilds a per-message list from it
 * hands every message a fresh array each time. Svelte takes a fresh array for
 * a changed prop and re-renders messages that did not change. This remembers
 * the previous result and hands its arrays back for as long as the items
 * above a position are the same — true for every message the store did not
 * touch, since it keeps those objects' identity.
 *
 * @example
 * const citationsBefore = createStablePrefixes<UrlCitation>();
 * // In a `$derived`, re-evaluated on every store update:
 * const before = citationsBefore(groups.map(group => documentCitationsOf(group.message.citations)));
 * before[groupIndex]; // last time's array, unless a group above changed
 */
export function createStablePrefixes<T>() {
    let previous: Previous<T> | undefined;

    /**
     * `before[i]`: every item of `base` and of the chunks before `i`, so
     * `before[0]` is `base` itself. `base` is read, never mutated.
     */
    return (
        chunks: ReadonlyArray<ReadonlyArray<T>>,
        base: ReadonlyArray<T> = NOTHING
    ): ReadonlyArray<ReadonlyArray<T>> => {
        const before: Array<ReadonlyArray<T>> = [];
        const after: Array<ReadonlyArray<T>> = [];
        let cumulative = base;

        for (const [index, chunk] of chunks.entries()) {
            before.push(cumulative);

            const last = previous;
            const kept = last !== undefined
                && last.before[index] === cumulative
                && sameItems(last.chunks[index], chunk);

            if (kept) {
                cumulative = last.after[index];
            } else if (chunk.length > 0) {
                cumulative = [...cumulative, ...chunk];
            }

            after.push(cumulative);
        }

        previous = {chunks, before, after};

        return before;
    };
}

const NOTHING: ReadonlyArray<never> = [];

interface Previous<T> {
    chunks: ReadonlyArray<ReadonlyArray<T>>;
    before: ReadonlyArray<ReadonlyArray<T>>;
    after: ReadonlyArray<ReadonlyArray<T>>;
}

function sameItems<T>(previous: ReadonlyArray<T> | undefined, next: ReadonlyArray<T>): boolean {
    return previous !== undefined && previous.length === next.length && previous.every((item, index) => item === next[index]);
}
