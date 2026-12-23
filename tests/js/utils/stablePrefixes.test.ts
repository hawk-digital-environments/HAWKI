import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createStablePrefixes} from '$lib/utils/stablePrefixes.js';

// One prefix per chunk: `result[i]` is everything before chunk `i`. A trailing
// empty chunk makes the total visible as the prefix before it.

test('prefixes keep their arrays while the chunks hold the same items', () => {
    const before = createStablePrefixes<string>();
    const first = before([['a'], [], ['b'], []]);

    assert.deepEqual(first, [[], ['a'], ['a'], ['a', 'b']]);
    // Rebuilt chunks with the same items: what the chat store yields per packet.
    const second = before([['a'], [], ['b'], []]);

    first.forEach((prefix, index) => assert.equal(second[index], prefix, `prefix ${index} is last time's array`));
});

test('a changed chunk replaces its own prefix and every one after it', () => {
    const before = createStablePrefixes<string>();
    const first = before([['a'], ['b'], ['c'], []]);
    const second = before([['a'], ['x'], ['c'], []]);

    assert.deepEqual(first, [[], ['a'], ['a', 'b'], ['a', 'b', 'c']]);
    assert.equal(second[0], first[0], 'nothing above the first chunk changed');
    assert.equal(second[1], first[1], 'the first chunk is the same');
    assert.deepEqual(second[2], ['a', 'x']);
    assert.notEqual(second[2], first[2]);
    assert.deepEqual(second[3], ['a', 'x', 'c']);
    assert.notEqual(second[3], first[3]);
});

test('empty chunks hand the prefix through', () => {
    const before = createStablePrefixes<string>();
    const result = before([[], ['a'], []]);

    assert.deepEqual(result, [[], [], ['a']]);
    assert.equal(result[0], result[1], 'a leading empty chunk adds nothing');
});

test('the base opens every prefix and is passed by reference', () => {
    const before = createStablePrefixes<string>();
    const base = ['base'];
    const result = before([['a'], []], base);

    assert.equal(result[0], base);
    assert.deepEqual(result[1], ['base', 'a']);
});

test('a list that grows keeps the prefixes it had, one that shrinks drops the rest', () => {
    const before = createStablePrefixes<string>();
    const two = before([['a'], ['b']]);
    const three = before([['a'], ['b'], ['c']]);

    assert.equal(three[0], two[0]);
    assert.equal(three[1], two[1], 'the positions both lists have keep their arrays');
    assert.deepEqual(three[2], ['a', 'b'], 'the new position sees everything above it');

    const one = before([['a']]);

    assert.equal(one[0], two[0]);
    assert.equal(one.length, 1, 'the positions beyond the list are gone');
});
