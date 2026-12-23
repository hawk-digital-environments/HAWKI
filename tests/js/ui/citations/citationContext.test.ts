import {describe, it} from 'node:test';
import assert from 'node:assert/strict';
import {CitationContext} from '$lib/components/ui/citations/CitationContext.js';

describe('CitationContext', () => {
    it('reveals the list before it focuses the addressed tile', () => {
        const context = new CitationContext();
        const calls: string[] = [];
        context.onReveal(() => calls.push('reveal'));
        context.onFocusCitation('a', () => calls.push('focus a'));

        context.focusCitation('a');

        assert.deepEqual(calls, ['reveal', 'focus a']);
    });

    it('only the addressed tile reacts, and every reveal listener runs', () => {
        const context = new CitationContext();
        const calls: string[] = [];
        context.onReveal(() => calls.push('reveal 1'));
        context.onReveal(() => calls.push('reveal 2'));
        context.onFocusCitation('a', () => calls.push('focus a'));
        context.onFocusCitation('b', () => calls.push('focus b'));

        context.focusCitation('b');

        assert.deepEqual(calls, ['reveal 1', 'reveal 2', 'focus b']);
    });

    it('stops calling a listener once it is unregistered', () => {
        const context = new CitationContext();
        const calls: string[] = [];
        const offReveal = context.onReveal(() => calls.push('reveal'));
        const offFocus = context.onFocusCitation('a', () => calls.push('focus a'));

        context.focusCitation('a');
        offReveal();
        offFocus();
        context.focusCitation('a');

        assert.deepEqual(calls, ['reveal', 'focus a']);
    });
});
