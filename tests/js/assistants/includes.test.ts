import assert from 'node:assert/strict';
import {readFileSync, readdirSync, statSync} from 'node:fs';
import {join} from 'node:path';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';
import {
    ASSISTANT_DETAIL_INCLUDES,
    ASSISTANT_DRAFT_DETAIL_INCLUDES,
    ASSISTANT_DRAFT_DISPLAY_INCLUDES,
    ASSISTANT_EDIT_INCLUDES,
    ASSISTANT_LIST_INCLUDES,
    ASSISTANT_ROW_INCLUDES
} from '../../../resources/js/plugins/assistants/api/resources/assistantsClient.js';

/**
 * The include paths the plugin requests are a contract with the backend: a
 * path that names no relationship answers 400, and a store polling in the
 * background turns that into an endless loop of failed requests. Content
 * moved under the content rows, so an identity-level content relationship is
 * always a stale path.
 *
 * `tests/Feature/Api/Assistant/AssistantContentIncludeTest.php` requests the
 * same sets against the real serializer; keep the two in sync.
 */

const ROOT = fileURLToPath(new URL('../../../', import.meta.url));
const PLUGIN = join(ROOT, 'resources/js/plugins/assistants');

/** Relationships that only exist below a content row (`draft.`/`release.`/…), never on the identity. */
const ROW_ONLY = [
    'assistant_user_prompts',
    'assistant_attachments',
    'assistant_setting_values',
    'ai_tools',
    'assistant_avatar',
    'assistant_tags',
    'assistant_versions',
    'assistant_review'
];

function sourceFiles(dir: string): string[] {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);

        return statSync(path).isDirectory() ? sourceFiles(path) : /\.(ts|svelte)$/.test(name) ? [path] : [];
    });
}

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
        if (source[index] === '(') {
            depth++;
        } else if (source[index] === ')' && --depth === 0) {
            return source.slice(open + 1, index);
        }
    }

    return source.slice(open + 1);
}

/** Every include literal written at an assistant read (`getAssistant(…)`, `listAssistants(…)`) in the plugin. */
function includeLiteralsAtReads(): Set<string> {
    const literals = new Set<string>();

    for (const file of sourceFiles(PLUGIN)) {
        const source = withoutComments(readFileSync(file, 'utf8'));

        for (const match of source.matchAll(/\b(?:getAssistant|listAssistants)\(/g)) {
            const argument = callArgument(source, match.index! + match[0].length - 1);

            for (const list of argument.matchAll(/include:\s*\[([^\]]*)\]/g)) {
                for (const literal of list[1]!.matchAll(/['"]([^'"]+)['"]/g)) {
                    literals.add(literal[1]!);
                }
            }
            for (const single of argument.matchAll(/include:\s*['"]([^'"]+)['"]/g)) {
                literals.add(single[1]!);
            }
        }
    }

    return literals;
}

const atReads = includeLiteralsAtReads();

test('include constants: the plugin requests content below the rows, mirrored in the backend contract test', () => {
    assert.deepEqual([...ASSISTANT_LIST_INCLUDES], [
        'creator',
        'assistant_category',
        'release.assistant_avatar',
        'release.assistant_tags',
        'remixed_assistant.release'
    ]);
    assert.deepEqual([...ASSISTANT_DETAIL_INCLUDES], [
        'creator',
        'assistant_category',
        'release.assistant_tags',
        'release.assistant_avatar',
        'remixed_assistant.release',
        'remix_creator'
    ]);
    assert.deepEqual([...ASSISTANT_EDIT_INCLUDES], [
        'creator',
        'remix_creator',
        'draft.assistant_category',
        'draft.assistant_avatar',
        'draft.assistant_tags',
        'draft.assistant_user_prompts',
        'draft.assistant_setting_values.setting',
        'draft.assistant_attachments',
        'draft.ai_tools',
        'release',
        'pending_release.assistant_attachments',
        'reviews'
    ]);
    assert.deepEqual([...ASSISTANT_ROW_INCLUDES], [
        'assistant_category',
        'assistant_avatar',
        'assistant_tags',
        'assistant_user_prompts',
        'assistant_setting_values.setting',
        'assistant_attachments',
        'ai_tools'
    ]);
    // An unreleased assistant's cards and detail read its draft row — without these they render nameless.
    assert.deepEqual([...ASSISTANT_DRAFT_DISPLAY_INCLUDES], [
        'draft.assistant_category',
        'draft.assistant_avatar',
        'draft.assistant_tags'
    ]);
    assert.deepEqual([...ASSISTANT_DRAFT_DETAIL_INCLUDES], [
        'draft.assistant_category',
        'draft.assistant_avatar',
        'draft.assistant_tags',
        'draft.assistant_user_prompts',
        'draft.assistant_setting_values.setting'
    ]);
});

test('include constants: no identity-level content relationship is requested', () => {
    for (const path of [
        ...ASSISTANT_LIST_INCLUDES,
        ...ASSISTANT_DETAIL_INCLUDES,
        ...ASSISTANT_EDIT_INCLUDES,
        ...ASSISTANT_DRAFT_DETAIL_INCLUDES
    ]) {
        assert.ok(!ROW_ONLY.includes(path), `${path} only exists below a content row`);
    }
});

test('every assistant read in the plugin requests valid include paths', () => {
    assert.ok(atReads.size >= 6, `the scan should find the plugin's reads (found ${atReads.size} include literals)`);
    const stale = [...atReads].filter((path) => ROW_ONLY.includes(path));
    assert.deepEqual(stale, [], 'identity-level content relationships only exist below a content row');
});

test('the includes written at assistant reads are the ones the backend contract test mirrors', () => {
    assert.deepEqual([...atReads].sort(), [
        'assistant_feedback',
        'assistant_feedback.user',
        'draft',
        'draft.assistant_attachments',
        'pending_release',
        'release.assistant_user_prompts',
        'reviews'
    ]);
});
