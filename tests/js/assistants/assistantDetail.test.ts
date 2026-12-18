import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';

/**
 * A new draft has no handle until it has a name (the handle is stored as
 * `null` while drafting). Its owner can open such a draft's detail from
 * "Entwürfe" — which must not render a bare "@".
 */

const detail = readFileSync(
    fileURLToPath(new URL('../../../resources/js/plugins/assistants/modules/dashboard/components/assistantDetail/AssistantDetail.svelte', import.meta.url)),
    'utf8'
);

test('the detail shows its handle line only for an assistant that has a handle', () => {
    assert.match(detail, /\{#if assistant\.handle\}\s*<p class="handle">@/);
    assert.equal(detail.match(/<p class="handle">/g)?.length, 1, 'the handle is rendered in exactly one place');
});
