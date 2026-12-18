import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';
import {ReviewDetailWireSchema, toReviewTarget} from '../../../resources/js/plugins/assistants/admin/api/schemas.js';

/**
 * The reviewer's read-only steps name a setting by what the author's select
 * showed — the option's label ("Locker") — not by the stored key ("casual").
 * The labels ride on the wire as the setting's `ui_options`, which the target's
 * validation has to keep, and the view has to use.
 */

const stepView = readFileSync(
    fileURLToPath(
        new URL('../../../resources/js/plugins/assistants/admin/components/readonlySteps/ReadonlySteps.svelte', import.meta.url)
    ),
    'utf8'
);

test('the review target keeps a setting value’s picker options', () => {
    const target = toReviewTarget(
        ReviewDetailWireSchema.parse({
            id: '7',
            status: 'open',
            assistant_version: {
                id: '11',
                assistant_setting_values: [
                    {id: '27', value: 'casual', setting: {id: '2', key: 'formality', ui_options: [{value: 'casual', label: 'Locker'}]}}
                ]
            }
        })
    );

    const [value] = target.submitted?.assistant_setting_values ?? [];
    assert.equal(value.value, 'casual');
    assert.deepEqual(value.setting?.ui_options, [{value: 'casual', label: 'Locker'}]);
});

test('the read-only steps show a setting value by its option label', () => {
    assert.match(stepView, /ui_options\?\.find\(\(candidate\) => candidate\.value === value\.value\)/);
    assert.doesNotMatch(stepView, /String\(value\.value/, 'the stored key must not be shown as the value');
});
