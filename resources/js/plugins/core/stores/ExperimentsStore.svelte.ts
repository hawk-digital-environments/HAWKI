import type {DataStore} from '$lib/kernel/stores/types.js';
import type {HawkiApp} from '$lib/kernel/HawkiApp.js';

/** Union of all known experiment ids. Extend when adding a new experiment. */
export type ExperimentId = 'statsForNerds' | 'htmlPreviewScripts';

export interface ExperimentDefinition {
    id: ExperimentId;
    /** Translator key for the toggle row title on the experiments settings page. */
    titleKey: string;
    /** Translator key for the toggle row description on the experiments settings page. */
    descriptionKey: string;
    /** State before the user ever toggles the flag (a persisted value always
     *  wins). Off unless set — use for experiments that ship enabled. */
    defaultEnabled?: boolean;
}

/** Registry of all available experiments, rendered by `ExperimentsSettings`. */
const EXPERIMENTS: ExperimentDefinition[] = [
    {
        id: 'statsForNerds',
        titleKey: 'ui.settings.experiments.flags.statsForNerds.title',
        descriptionKey: 'ui.settings.experiments.flags.statsForNerds.description'
    },
    {
        id: 'htmlPreviewScripts',
        titleKey: 'ui.settings.experiments.flags.htmlPreviewScripts.title',
        descriptionKey: 'ui.settings.experiments.flags.htmlPreviewScripts.description',
        defaultEnabled: true
    }
];

declare module '$lib/kernel/extendableTypes.js' {
    interface HawkiDataStores {
        'experiments': ExperimentsStore;
    }
}

const STORAGE_KEY = 'hawkiExperiments';

/**
 * Reactive store for client-side experiment flags (opt-in feature toggles).
 *
 * Flags are persisted in `localStorage` under a single JSON object, so they
 * are per-browser preferences without any server round trip. Unknown or unset
 * flags fall back to the experiment's registered default (off unless it
 * declares `defaultEnabled`).
 *
 * The registry of available experiments lives in this module ({@link EXPERIMENTS});
 * the settings page renders it, feature code only asks `isEnabled(...)`.
 *
 * @example
 * import {useStore} from '$lib/app/hooks/useStore.svelte.js';
 * const experiments = useStore('experiments');
 * // Read (reactive — tracks inside $derived/templates)
 * const showStats = $derived(experiments.isEnabled('statsForNerds'));
 * // Write
 * experiments.setEnabled('statsForNerds', true);
 */
export class ExperimentsStore implements DataStore {
    public readonly name = 'experiments';

    private _flags = $state<Partial<Record<ExperimentId, boolean>>>({});
    private app: HawkiApp | null = null;

    public async loadData(app: HawkiApp): Promise<void> {
        this.app = app;
        this._flags = readPersistedFlags(app);
    }

    /** All registered experiments, for the settings page. */
    public get list(): ExperimentDefinition[] {
        return EXPERIMENTS;
    }

    /** Whether the given experiment is enabled: the persisted value if the
     *  user ever toggled it, else the experiment's registered default.
     *  Reactive — reading it inside a `$derived` or component template tracks
     *  it automatically. */
    public isEnabled(id: ExperimentId): boolean {
        const persisted = this._flags[id];
        if (persisted !== undefined) {
            return persisted;
        }
        return EXPERIMENTS.find(experiment => experiment.id === id)?.defaultEnabled ?? false;
    }

    /** Enables/disables an experiment and persists the preference. */
    public setEnabled(id: ExperimentId, enabled: boolean): void {
        this._flags = {...this._flags, [id]: enabled};
        this.app?.localStorage.setItem(STORAGE_KEY, JSON.stringify(this._flags));
    }
}

function readPersistedFlags(app: HawkiApp): Partial<Record<ExperimentId, boolean>> {
    try {
        const raw = app.localStorage.getItem(STORAGE_KEY);
        if (!raw) {
            return {};
        }
        const parsed = JSON.parse(raw);
        return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
    } catch {
        // A corrupt value falls back to every experiment's registered default.
        return {};
    }
}
