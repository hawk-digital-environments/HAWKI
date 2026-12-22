import assert from 'node:assert/strict';
import {readFileSync, readdirSync, statSync} from 'node:fs';
import {join} from 'node:path';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';
import {ReleaseMode} from '../../../resources/js/plugins/assistants/types/assistant/ReleaseMode.js';
import {ReviewStage} from '../../../resources/js/plugins/assistants/types/assistant/ReviewStage.js';

/**
 * Every translation key the assistants plugin references must exist in both
 * languages: a missing one renders as "Missing translation: …" in the UI,
 * and nothing else — neither the type checker nor a schema — notices. The
 * translator merges every file of a language, so keys of other domains
 * (`ui.…`) count as well.
 */

const ROOT = fileURLToPath(new URL('../../../', import.meta.url));
const PLUGIN = join(ROOT, 'resources/js/plugins/assistants');
const LANGUAGE_DIR = join(ROOT, 'resources/language');
const LANGUAGES = {en: 'en_US', de: 'de_DE'};

function sourceFiles(dir: string): string[] {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        return statSync(path).isDirectory() ? sourceFiles(path) : /\.(ts|svelte)$/.test(name) ? [path] : [];
    });
}

function languageFiles(locale: string): string[] {
    return readdirSync(LANGUAGE_DIR).filter((name) => name.endsWith(`_${locale}.json`)).map((name) => join(LANGUAGE_DIR, name));
}

function leafKeys(files: string[]): Set<string> {
    const keys = new Set<string>();
    const walk = (node: unknown, prefix: string): void => {
        if (typeof node !== 'object' || node === null) {
            keys.add(prefix);
            return;
        }
        for (const [name, value] of Object.entries(node)) {
            walk(value, prefix ? `${prefix}.${name}` : name);
        }
    };
    for (const file of files) {
        walk(JSON.parse(readFileSync(file, 'utf8')), '');
    }

    return keys;
}

const keys = {en: leafKeys(languageFiles(LANGUAGES.en)), de: leafKeys(languageFiles(LANGUAGES.de))};

/** The source without its comments, which quote file names and keys that are not rendered. */
function withoutComments(source: string): string {
    return source
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/<!--[\s\S]*?-->/g, '')
        .replace(/^\s*\/\/.*$/gm, '');
}

/** The argument of the call opening at `open`: the text up to its matching bracket. */
function callArgument(source: string, open: number): string {
    let depth = 1;

    for (let index = open + 1; index < source.length; index++) {
        const character = source[index];

        if (character === '(') {
            depth++;
        } else if (character === ')' && --depth === 0) {
            return source.slice(open + 1, index);
        }
    }

    return source.slice(open + 1);
}

/**
 * The translation references the plugin hands to the translator — the
 * arguments of its `__(…)`/`translate(…)` calls and its `labelKey:` values —
 * as exact keys and as the prefixes of keys built from a template
 * (`assistants.review.status.${…}`). Route names share the `assistants.`
 * prefix with keys but never reach the translator, so they are not picked up.
 */
function referencedKeys(): {exact: Set<string>; families: Set<string>} {
    const exact = new Set<string>();
    const families = new Set<string>();

    const collect = (text: string): void => {
        for (const match of text.matchAll(/(['"])([a-z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_]+)+)\1/g)) {
            exact.add(match[2]!);
        }
        for (const match of text.matchAll(/`([a-z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_]*)*?)\$\{/g)) {
            families.add(match[1]!);
        }
    };

    for (const file of sourceFiles(PLUGIN)) {
        const source = withoutComments(readFileSync(file, 'utf8'));

        for (const match of source.matchAll(/\b(?:__|translate)\(/g)) {
            collect(callArgument(source, match.index! + match[0].length - 1));
        }
        for (const match of source.matchAll(/labelKey:\s*(['"])([a-z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_]+)+)\1/g)) {
            exact.add(match[2]!);
        }
    }

    return {exact, families};
}

const referenced = referencedKeys();

test('every translation key the plugin references exists in both language files', () => {
    assert.ok(referenced.exact.size > 150, `the scan should find the plugin's keys (found ${referenced.exact.size})`);
    for (const [language, known] of Object.entries(keys)) {
        const missing = [...referenced.exact].filter((key) => !known.has(key)).sort();
        assert.deepEqual(missing, [], `${language}: referenced but not defined`);
    }
});

test('every dynamic key family the plugin builds has keys in both language files', () => {
    assert.ok(referenced.families.size > 5, `the scan should find the plugin's key families (found ${referenced.families.size})`);
    for (const [language, known] of Object.entries(keys)) {
        const missing = [...referenced.families].filter((family) => ![...known].some((key) => key.startsWith(family))).sort();
        assert.deepEqual(missing, [], `${language}: a key family is built but has no keys`);
    }
});

/** Families whose variants are known: `[prefix, suffix, variants]`. */
const ENUM_FAMILIES: Array<[string, string, string[]]> = [
    ['assistants.review.status.', '', Object.values(ReviewStage)],
    ['assistants.admin.queue.status.', '', Object.values(ReviewStage)],
    ['assistants.admin.queue.tab.', '', [...Object.values(ReviewStage), 'all']],
    ['assistants.release_stage.', '', Object.values(ReleaseMode)],
    ['assistants.builder.publish.state.', '', ['draft', 'under_review', 'in_preparation', 'released', 'denied', 'canceled', 'blocked']],
    ['assistants.builder.publish.state_hint.', '', ['draft', 'under_review', 'in_preparation', 'released', 'denied', 'canceled', 'blocked']],
    ['assistants.publish_dialog.stage.', '_label', ['private', 'organizational', 'federated']],
    ['assistants.publish_dialog.stage.', '_description', ['private', 'organizational', 'federated']],
    ['assistants.admin.detail.decision_', '_label', ['approved', 'denied']],
    ['assistants.admin.detail.decision_', '_description', ['approved', 'denied']],
    ['assistants.admin.detail.decided_', '', ['approved', 'denied', 'canceled']],
    ['assistants.admin.detail.toast.', '', ['approved', 'denied', 'open', 'abort', 'failed', 'unpublished']],
    ['assistants.builder.', '.title', ['general', 'model', 'behaviour', 'knowledge']],
    ['assistants.builder.', '.description', ['general', 'model', 'behaviour', 'knowledge']]
];

test('every variant of the enum-driven key families is translated', () => {
    for (const [language, known] of Object.entries(keys)) {
        const missing = ENUM_FAMILIES.flatMap(([prefix, suffix, variants]) =>
            variants.filter((variant) => !known.has(`${prefix}${variant}${suffix}`)).map((variant) => `${prefix}${variant}${suffix}`)
        ).sort();
        assert.deepEqual(missing, [], `${language}: untranslated variants`);
    }
});

test('both language files carry the same keys', () => {
    const en = [...keys.en].sort();
    const de = [...keys.de].sort();
    assert.deepEqual(en, de);
});
