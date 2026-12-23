import {test} from 'node:test';
import assert from 'node:assert/strict';
import {hostnameWithoutWww} from '$lib/utils/url.js';

test('hostnameWithoutWww: the host without a leading www.', () => {
    assert.equal(hostnameWithoutWww('https://www.example.com/a?b=1#c'), 'example.com');
    assert.equal(hostnameWithoutWww('http://sub.example.com'), 'sub.example.com');
    assert.equal(hostnameWithoutWww('https://example.com'), 'example.com');
});

test('hostnameWithoutWww: what is not an absolute URL is handed back unchanged', () => {
    assert.equal(hostnameWithoutWww('/api/hawki/v1/proxy/storage/a.pdf'), '/api/hawki/v1/proxy/storage/a.pdf');
    assert.equal(hostnameWithoutWww(''), '');
    assert.equal(hostnameWithoutWww('not a url'), 'not a url');
});
