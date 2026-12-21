import {debounce} from '$lib/utils/debounce';
import {SEARCH_MIN_LENGTH, searchUsers, type ShareUserCandidate} from '$plugins/assistants/api/resources/usersClient.js';

const DEBOUNCE_MS = 250;

/**
 * The user lookup behind the share dialog and the submission-blocks page: a
 * debounced server search in which a slow earlier answer never overwrites a
 * newer one, and nothing queued before a {@link reset} lands after it.
 */
export class UserSearch {
    query = $state('');
    results = $state.raw<ShareUserCandidate[]>([]);
    /** A lookup is in flight. */
    searching = $state(false);
    /** The last lookup failed (its cause is logged); the results are empty then. */
    failed = $state(false);

    /** Sequence of the latest lookup: a slow older answer carries a lower one. */
    private seq = 0;
    /** Bumped by {@link reset}, which every lookup started or queued before it compares itself against. */
    private generation = 0;

    private readonly run = debounce((value: string, generation: number): void => {
        if (generation === this.generation) void this.lookup(value);
    }, DEBOUNCE_MS);

    constructor(
        /** Sees every result list as it arrives. */
        private readonly onResults: (found: ShareUserCandidate[]) => void = () => {}
    ) {
    }

    /** The typed text changed: remember it and queue a lookup. */
    type(text: string): void {
        this.query = text;
        this.search(text);
    }

    /** Queues a lookup for the given text, leaving {@link query} as it is. */
    search(text: string): void {
        this.run(text, this.generation);
    }

    /** Clears the search: the text, the results and every lookup still queued or in flight. */
    reset(): void {
        this.generation++;
        this.seq++;
        this.query = '';
        this.results = [];
        this.searching = false;
        this.failed = false;
    }

    private async lookup(value: string): Promise<void> {
        const seq = ++this.seq;
        const trimmed = value.trim();

        if (trimmed.length < SEARCH_MIN_LENGTH) {
            this.results = [];
            this.searching = false;
            this.failed = false;
            return;
        }

        this.searching = true;
        this.failed = false;

        try {
            const found = await searchUsers(trimmed);
            if (seq !== this.seq) return;
            this.results = found;
            this.onResults(found);
        } catch (err) {
            if (seq !== this.seq) return;
            this.results = [];
            this.failed = true;
            console.error('User search failed:', err);
        } finally {
            if (seq === this.seq) this.searching = false;
        }
    }
}
