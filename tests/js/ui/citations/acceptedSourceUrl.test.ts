import {describe, it} from 'node:test';
import assert from 'node:assert/strict';
import {acceptedSourceUrl} from '$lib/components/ui/citations/acceptedSourceUrl.js';

describe('acceptedSourceUrl', () => {
    it('accepts http(s) destinations unchanged and hands them back verbatim', () => {
        assert.equal(acceptedSourceUrl('https://example.com/a?b=1#c'), 'https://example.com/a?b=1#c');
        assert.equal(acceptedSourceUrl('http://example.com'), 'http://example.com');
        assert.equal(acceptedSourceUrl(' https://example.com/padded '), ' https://example.com/padded ');
        assert.equal(acceptedSourceUrl('//cdn.example.com/file.pdf'), '//cdn.example.com/file.pdf');
        assert.equal(acceptedSourceUrl('/api/hawki/v1/proxy/storage/assistant-1.pdf'), '/api/hawki/v1/proxy/storage/assistant-1.pdf');
    });

    it('rejects anything that must not become navigation', () => {
        assert.equal(acceptedSourceUrl('javascript:alert(1)'), undefined);
        assert.equal(acceptedSourceUrl('JAVASCRIPT:alert(1)'), undefined);
        assert.equal(acceptedSourceUrl('data:text/html,<script>alert(1)</script>'), undefined);
        assert.equal(acceptedSourceUrl('vbscript:msgbox(1)'), undefined);
        assert.equal(acceptedSourceUrl('mailto:someone@example.com'), undefined);
    });

    it('rejects a missing source', () => {
        assert.equal(acceptedSourceUrl(''), undefined);
        assert.equal(acceptedSourceUrl('   '), undefined);
    });
});
