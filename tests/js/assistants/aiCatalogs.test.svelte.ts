import { strict as assert } from 'node:assert';
import { test } from 'node:test';
import { AiModelStore } from '../../../resources/js/plugins/core/stores/AiModelStore.svelte.js';
import { AiToolStore } from '../../../resources/js/plugins/core/stores/AiToolStore.svelte.js';
import { ensureAiCatalogsLoaded } from '../../../resources/js/plugins/assistants/modules/builder/contexts/builderUtils.js';
import { capability, model, standalone, tool, translator } from '../tools/fixtures.js';

const CATALOG_RESOURCES = ['ai-model-flags', 'ai-models', 'ai-tool-capabilities', 'ai-tools', 'system-models'];

function appFixture() {
    const models = new AiModelStore();
    const tools = new AiToolStore();
    const calls: string[] = [];
    const responses: Record<string, unknown[]> = {
        'ai-models': [model],
        'system-models': [],
        'ai-model-flags': [],
        'ai-tools': [tool, standalone],
        'ai-tool-capabilities': [capability]
    };
    const app: any = {
        connection: { isAuthenticated: true, userinfo: { id: 1 } },
        localization: { translator },
        restApi: {
            getResourceCollection: async (name: string) => {
                calls.push(name);
                return responses[name];
            }
        }
    };
    return { app, models, tools, calls, responses };
}

test('ready catalogs are not fetched again', async () => {
    const f = appFixture();
    await f.models.loadData(f.app);
    await f.tools.loadData(f.app);
    f.calls.length = 0;

    assert.equal(await ensureAiCatalogsLoaded(f.app, f.models, f.tools), true);
    assert.deepEqual(f.calls, []);
});

test('unready catalogs are loaded as a whole before a save judges against them', async () => {
    const f = appFixture();

    assert.equal(await ensureAiCatalogsLoaded(f.app, f.models, f.tools), true);
    assert.equal(f.models.authorizationState, 'ready');
    assert.equal(f.tools.authorizationState, 'ready');
    assert.deepEqual([...f.calls].sort(), CATALOG_RESOURCES);

    // A refresh in flight keeps the old data around; both catalogs are re-fetched together.
    f.calls.length = 0;
    f.tools.authorizationState = 'refreshing';
    assert.equal(await ensureAiCatalogsLoaded(f.app, f.models, f.tools), true);
    assert.deepEqual([...f.calls].sort(), CATALOG_RESOURCES);
});

test('a catalog that cannot be loaded is reported, not thrown', async () => {
    const f = appFixture();
    f.app.restApi.getResourceCollection = async (name: string) => {
        if (name === 'ai-tools') throw new Error('boom');
        return f.responses[name];
    };
    const logged: unknown[][] = [];
    const originalError = console.error;
    console.error = (...args: unknown[]) => {
        logged.push(args);
    };

    try {
        assert.equal(await ensureAiCatalogsLoaded(f.app, f.models, f.tools), false);
    } finally {
        console.error = originalError;
    }

    assert.equal(logged.length, 1);
    assert.equal(f.models.authorizationState, 'ready');
    assert.equal(f.tools.authorizationState, 'unknown');
});

test('without a session there is nothing to load', async () => {
    const f = appFixture();
    f.app.connection = { isAuthenticated: false, userinfo: { id: 1 } };

    assert.equal(await ensureAiCatalogsLoaded(f.app, f.models, f.tools), false);
    assert.deepEqual(f.calls, []);
});
