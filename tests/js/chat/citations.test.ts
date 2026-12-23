import assert from 'node:assert/strict';
import {test} from 'node:test';
import {
    carryOverDocumentCitations,
    documentCitationsOf,
    normalizeDocumentName,
    rewriteDocumentCitationMarkers,
    rewriteDocumentCitationMarkersForText
} from '../../../resources/js/plugins/core/modules/chat/components/message/rewriteDocumentCitationMarkers.js';
import {dedupeCitations} from '../../../resources/js/plugins/core/modules/chat/components/message/dedupeCitations.js';
import {CITATION_ANCHOR_PREFIX} from '../../../resources/js/plugins/core/modules/chat/components/message/injectCitationsIntoMarkdown.js';

/** Minimal enriched-citation factory; only the fields the rewrite consumes matter. */
function citation(overrides = {}) {
    return {
        url: 'https://example.test/doc',
        title: null,
        ranges: [],
        identifier: 'id-' + Math.random().toString(36).slice(2, 8),
        document: false,
        ...overrides
    };
}

/** Identifier factory for dedupe tests: deterministic, one fresh id per entry. */
function sequencedIdentifier() {
    let n = 0;
    return () => `mount-${++n}`;
}

test('normalization is trim/whitespace/case only — no structural guessing', () => {
    assert.equal(normalizeDocumentName('  Pisa-Studie_  DIE ZEIT.PDF '), 'pisa-studie_ die zeit.pdf');
    // Exact names up to trivial variance; no suffix or extension tricks.
    assert.equal(normalizeDocumentName('Report-3-1.pdf'), 'report-3-1.pdf');
    assert.equal(normalizeDocumentName('Notes.txt'), 'notes.txt');
});

test('document markers resolve to numbered chips for matching document citations', () => {
    const docs = [
        citation({document: true, title: 'Pisa-Studie_ Die Impfung gegen Dummheit _ DIE ZEIT.pdf', identifier: 'doc-1'}),
        citation({document: true, title: 'notes.txt', identifier: 'doc-2'})
    ];

    const result = rewriteDocumentCitationMarkers(
        'Leistungen sinken [[Pisa-Studie_ Die Impfung gegen Dummheit _ DIE ZEIT.pdf]] weltweit.',
        docs
    );

    assert.equal(result, 'Leistungen sinken [1](#citation-doc-1) weltweit.');
});

test('markers match case/whitespace variance but not structurally different names', () => {
    const docs = [citation({document: true, title: 'Report.pdf', identifier: 'doc-1'})];

    // Trivial variance resolves…
    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[ report.PDF ]] here.', docs),
        'Claim [1](#citation-doc-1) here.'
    );
    // …a suffixed name is a different document name: honest degradation, never a guessed link.
    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[Report-3-1.pdf]] here.', docs),
        'Claim [Report-3-1.pdf] here.'
    );
});

test('side-by-side markers for one claim become adjacent chips', () => {
    const docs = [
        citation({title: 'https://web.example', identifier: 'web-1'}), // web source first: numbering follows tile order
        citation({document: true, title: 'a.pdf', identifier: 'doc-1'}),
        citation({document: true, title: 'b.pdf', identifier: 'doc-2'})
    ];

    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[a.pdf]][[b.pdf]].', docs),
        'Claim [2](#citation-doc-1)[3](#citation-doc-2).'
    );
});

test('messages without document citations keep [[…]] verbatim — no rewrite at all', () => {
    // The rewrite is exclusive to knowledge answers. Web-only messages
    // (provider citations) pass through untouched.
    const web = [citation({title: 'report.pdf', identifier: 'web-1', document: false})];

    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[report.pdf]].', web),
        'Claim [[report.pdf]].'
    );

    // No citations at all (plain chat, other models): byte-identical, so
    // code like bash conditionals or TOML headers is never mangled.
    assert.equal(
        rewriteDocumentCitationMarkers('Lost [[report.pdf]] citations.', []),
        'Lost [[report.pdf]] citations.'
    );
});

test('plain-chat code with [[…]] semantics is never touched: bash and TOML', () => {
    const bash = 'Run `[[ -f "$x" ]] && echo ok` or:\n\n```bash\nif [[ -f "$HOME/.profile" ]]; then\n  source "$HOME/.profile"\nfi\n```';
    const toml = '```toml\n[[package]]\nname = "hawki"\n```';

    assert.equal(rewriteDocumentCitationMarkers(bash, []), bash);
    assert.equal(rewriteDocumentCitationMarkers(toml, []), toml);
});

test('code segments stay verbatim while prose markers resolve in the same message', () => {
    const docs = [citation({document: true, title: 'setup.md', identifier: 'doc-1'})];
    const markdown = [
        'Follow [[setup.md]] first, then:',
        '',
        '```bash',
        'if [[ -f ".env" ]]; then source ".env"; fi',
        '```',
        '',
        'Inline code `[[setup.md]]` stays, prose [[setup.md]] resolves.',
        '',
        '~~~toml',
        '[[bin]]',
        'name = "tool"',
        '~~~'
    ].join('\n');

    assert.equal(
        rewriteDocumentCitationMarkers(markdown, docs),
        [
            'Follow [1](#citation-doc-1) first, then:',
            '',
            '```bash',
            'if [[ -f ".env" ]]; then source ".env"; fi',
            '```',
            '',
            'Inline code `[[setup.md]]` stays, prose [1](#citation-doc-1) resolves.',
            '',
            '~~~toml',
            '[[bin]]',
            'name = "tool"',
            '~~~'
        ].join('\n')
    );
});

test('duplicate document names are ambiguous: markers degrade, never guess a tile', () => {
    const docs = [
        citation({document: true, title: 'report.pdf', identifier: 'doc-1'}),
        citation({document: true, title: 'Report.PDF', identifier: 'doc-2'})
    ];

    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[report.pdf]] stays unlinked.', docs),
        'Claim [report.pdf] stays unlinked.'
    );
});

test('unmatched markers degrade to plain bracketed names', () => {
    const docs = [citation({document: true, title: 'other.pdf', identifier: 'doc-1'})];

    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[unknown.pdf]] stays readable.', docs),
        'Claim [unknown.pdf] stays readable.'
    );
});

test('while streaming (citations not yet arrived) raw markers show until completion', () => {
    // The MessageBody contract during a live stream: the citations array is
    // empty, so the rewrite is inert — the model's raw text streams through
    // and markers resolve into chips once the citation frames land.
    const live = 'Live view [[Pisa-Studie_ Die Impfung gegen Dummheit _ DIE ZEIT.pdf]] shows raw markers.';

    assert.equal(rewriteDocumentCitationMarkers(live, []), live);
});

test('strings without markers pass through byte-identical (provider messages)', () => {
    const markdown = 'Plain [1](#citation-x) provider chips and *italics* stay as they are.';
    assert.equal(rewriteDocumentCitationMarkers(markdown, [citation({document: true})]), markdown);
});

test('rewrite composes after provider injection without disturbing placed chips', () => {
    // What MessageBody produces: provider injection has already inserted
    // `[1](#citation-web-1)`; document markers are resolved afterwards.
    const citations = [
        citation({title: 'https://web.example', identifier: 'web-1'}),
        citation({document: true, title: 'report.pdf', identifier: 'doc-1'})
    ];
    const injected = 'Web claim [1](#citation-web-1) and doc claim [[report.pdf]].';

    assert.equal(
        rewriteDocumentCitationMarkers(injected, citations),
        'Web claim [1](#citation-web-1) and doc claim [2](#citation-doc-1).'
    );
});

test('marker regex does not span brackets of other markdown constructs', () => {
    const docs = [citation({document: true, title: 'a.pdf', identifier: 'doc-1'})];

    // A markdown link `[text](url)` and an ordered-list `[1]:`-style fragment
    // contain no `[[…]]` token and must survive unchanged.
    const markdown = 'See [link](https://x.test) and [[a.pdf]].';
    assert.equal(
        rewriteDocumentCitationMarkers(markdown, docs),
        'See [link](https://x.test) and [1](#citation-doc-1).'
    );
});

test('chip hrefs use the citation anchor prefix', () => {
    const docs = [citation({document: true, title: 'a.pdf', identifier: 'doc-9'})];
    const result = rewriteDocumentCitationMarkers('[[a.pdf]]', docs);
    assert.ok(result.startsWith(`[1](${CITATION_ANCHOR_PREFIX}doc-9)`), result);
});

test('dedupe merges same-URL citations and their ranges into one tile', () => {
    const merged = dedupeCitations([
        citation({url: 'https://web.example/a', ranges: [[0, 5]], title: 'A'}),
        citation({url: 'https://web.example/a', ranges: [[6, 9]]})
    ], sequencedIdentifier());

    assert.equal(merged.length, 1);
    assert.deepEqual(merged[0].ranges, [[0, 5], [6, 9]]);
    assert.equal(merged[0].title, 'A', 'first title wins, later one fills only if empty');
    assert.equal(merged[0].identifier, 'mount-1', 'one fresh mount-local identifier per tile');
});

test('dedupe keeps URL-less document citations as separate tiles', () => {
    // The bug this guards against: two different documents both carry an
    // empty URL and used to collapse into a single tile.
    const tiles = dedupeCitations([
        citation({document: true, url: '', title: 'a.pdf', identifier: 'server-1'}),
        citation({document: true, url: '', title: 'b.pdf', identifier: 'server-2'}),
        citation({url: 'https://web.example', identifier: 'server-3'})
    ], sequencedIdentifier());

    assert.equal(tiles.length, 3);
    assert.deepEqual(tiles.map(t => t.title), ['a.pdf', 'b.pdf', null]);
    assert.deepEqual(tiles.map(t => t.identifier), ['mount-1', 'mount-2', 'mount-3']);
});

test('dedupe collapses document citations that share a normalized title', () => {
    const tiles = dedupeCitations([
        citation({document: true, url: '', title: 'Report.PDF', identifier: 'server-1', ranges: [[0, 3]]}),
        citation({document: true, url: '', title: ' report.pdf ', identifier: 'server-2', ranges: [[4, 7]]})
    ], sequencedIdentifier());

    assert.equal(tiles.length, 1);
    assert.deepEqual(tiles[0].ranges, [[0, 3], [4, 7]]);
});

test('citeId markers resolve to numbered chips', () => {
    const docs = [
        citation({title: 'https://web.example', identifier: 'web-1'}),
        citation({document: true, title: 'Pisa-Studie_ …long doubled filename….pdf', citeId: 'D1', identifier: 'doc-1'})
    ];

    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[D1]] resolves.', docs),
        'Claim [2](#citation-doc-1) resolves.'
    );
    // Trivial variance on the token too.
    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[ d1 ]] resolves.', docs),
        'Claim [2](#citation-doc-1) resolves.'
    );
});

test('tagged citeIds resolve to numbered chips', () => {
    const docs = [citation({document: true, title: 'a.pdf', citeId: 'Q7KMD1', identifier: 'doc-1'})];

    assert.equal(
        rewriteDocumentCitationMarkers('Route [[Q7KMD1]] and [[Q7KMD1]][[Q7KMD2]].', docs),
        'Route [1](#citation-doc-1) and [1](#citation-doc-1).'
    );
});

test('unknown citeIds are dropped — an id the answer cannot explain is stale or invented', () => {
    const docs = [citation({document: true, title: 'a.pdf', citeId: 'AB12D1', identifier: 'doc-1'})];

    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[AB12D9]] stays readable.', docs),
        'Claim stays readable.'
    );
    // Name markers keep their readable degradation.
    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[unknown.pdf]] stays readable.', docs),
        'Claim [unknown.pdf] stays readable.'
    );
});

test('duplicate citeIds are ambiguous and are dropped', () => {
    const docs = [
        citation({document: true, title: 'a.pdf', citeId: 'D1', identifier: 'doc-1'}),
        citation({document: true, title: 'b.pdf', citeId: 'D1', identifier: 'doc-2'})
    ];

    assert.equal(
        rewriteDocumentCitationMarkers('Claim [[D1]] stays unlinked.', docs),
        'Claim stays unlinked.'
    );
});

test('stale citeId markers in an answer without document citations are dropped', () => {
    // A follow-up answer that made no tool call echoes an earlier answer's
    // marker: nothing explains it here, so it must not reach the reader.
    assert.equal(rewriteDocumentCitationMarkers('Schedule [[D1]]:', []), 'Schedule:');
    assert.equal(rewriteDocumentCitationMarkers('Please provide [[Q7KMD1]] the details [[Q7KMD2]].', []), 'Please provide the details.');

    // Hidden while streaming too; the chips appear once the citations land.
    assert.equal(rewriteDocumentCitationMarkers('Live view [[Q7KMD1]].', []), 'Live view.');
});

test('dropping a stale citeId never touches other [[…]] in the same message', () => {
    // The knowledge answers' guard only ever owns citeId-shaped markers: a
    // bash conditional or a TOML header next to one stays as written.
    assert.equal(
        rewriteDocumentCitationMarkers('TOML opens a table with [[package]]; see [[D1]].', []),
        'TOML opens a table with [[package]]; see.'
    );
    assert.equal(
        rewriteDocumentCitationMarkers('Shell tests with [[ -f "$x" ]]; see [[D1]].', []),
        'Shell tests with [[ -f "$x" ]]; see.'
    );
});

test('a citeId the model put in backticks or wrote bare still becomes a chip', () => {
    const docs = [citation({document: true, title: 'Antrag.pdf', citeId: '75RHD2', identifier: 'doc-1'})];
    const chip = '[1](#citation-doc-1)';

    // The failure seen live: the id in inline code, with a trailing space, no brackets.
    assert.equal(
        rewriteDocumentCitationMarkers('Auf den Vordrucken (wie dem Dokument `75RHD2 `) steht …', docs),
        `Auf den Vordrucken (wie dem Dokument ${chip}) steht …`
    );
    assert.equal(rewriteDocumentCitationMarkers('wie dem Dokument 75RHD2)', docs), `wie dem Dokument ${chip})`);
});

test('bracket-less ids count only where they cannot be ordinary text', () => {
    const docs = [citation({document: true, title: 'Antrag.pdf', citeId: '75RHD2', identifier: 'doc-1'})];

    // Whole words only.
    assert.equal(rewriteDocumentCitationMarkers('Die Form 75RHD2x und x75RHD2.', docs), 'Die Form 75RHD2x und x75RHD2.');
    // An id nothing explains stays as written: unlike a bracketed one, it may just be text.
    assert.equal(rewriteDocumentCitationMarkers('Siehe 75RHD9.', docs), 'Siehe 75RHD9.');
    // Other inline code is still code, and fenced code is never asked.
    assert.equal(
        rewriteDocumentCitationMarkers('Run `npm install` and `75RHD2 --help`.', docs),
        'Run `npm install` and `75RHD2 --help`.'
    );
    const block = '```\n75RHD2\n```';
    assert.equal(rewriteDocumentCitationMarkers(block, docs), block);

    // Without a run tag an id is never matched without its brackets: a bare D1 is ordinary text.
    const legacy = [citation({document: true, title: 'Antrag.pdf', citeId: 'D1', identifier: 'doc-1'})];
    assert.equal(rewriteDocumentCitationMarkers('Kapitel D1 und `D1`.', legacy), 'Kapitel D1 und `D1`.');
});

test('garbled long filenames degrade — no fuzzy guessing while the citeId contract is validated', () => {
    // This test verifies that the citation output from the model is not parsed or guessed for now.
    // In real world scenarios, the model may produce garbled filenames, and we should not attempt to guess the correct document.
    // This test is just for documentation purposes of design choices and awareness.
    const title = 'Pisa-Studie_ Die Impfung gegen Dummheit _ DIE ZEIT-3-1-1Pisa-Studie_ Die Impfung gegen Dummheit _ DIE ZEIT-3-1-1Pisa-Studie_ .pdf';
    const docs = [citation({document: true, title, identifier: 'doc-1'})];

    const garbled = 'Pisa-Studie_ Die Impfung gegen Dummheit _ DIE ZEIT-3-1-1Pisa-Studie_ Die ZEIT-3-1-1Pisa-Studie_ .pdf';

    assert.equal(
        rewriteDocumentCitationMarkers(`Claim [[${garbled}]] stays readable.`, docs),
        `Claim [${garbled}] stays readable.`
    );
});

test('dedupe merges the same document across searches by citeId', () => {
    const tiles = dedupeCitations([
        citation({document: true, url: '', title: 'Report.PDF', citeId: 'D1', ranges: [[0, 3]]}),
        citation({document: true, url: '', title: 'report.pdf', citeId: 'D1', ranges: [[4, 7]]}),
        citation({document: true, url: '', title: 'report.pdf', citeId: 'D2', ranges: [[8, 9]]})
    ], sequencedIdentifier());

    assert.equal(tiles.length, 2, 'same citeId collapses; a different citeId is a different document');
    assert.deepEqual(tiles[0].ranges, [[0, 3], [4, 7]]);
});

test('documentCitationsOf keeps only citeId-carrying knowledge documents', () => {
    const docs = documentCitationsOf([
        citation({title: 'https://web.example'}),
        citation({document: true, title: 'no-id.pdf'}),
        citation({document: true, title: 'a.pdf', citeId: 'AB12D1'})
    ]);

    assert.deepEqual(docs.map(doc => doc.title), ['a.pdf']);
    assert.deepEqual(documentCitationsOf(undefined), []);
});

test('carry-over restores the document an earlier answer cited under the same citeId', () => {
    const earlier = [citation({document: true, title: 'Form.pdf', url: 'https://example.test/form.pdf', citeId: 'D1', ranges: [[0, 3]]})];
    const markdown = 'Please provide [[D1]]:';

    const carried = carryOverDocumentCitations(markdown, [], earlier, sequencedIdentifier());

    assert.equal(carried.length, 1);
    assert.equal(carried[0].title, 'Form.pdf');
    assert.equal(carried[0].url, 'https://example.test/form.pdf');
    assert.equal(carried[0].identifier, 'mount-1', 'a fresh identifier: the earlier answer’s tile is another element');
    assert.deepEqual(carried[0].ranges, [], 'offsets belong to the other message');

    // Which turns the stale marker back into a chip with a tile.
    assert.equal(rewriteDocumentCitationMarkers(markdown, carried), 'Please provide [1](#citation-mount-1):');
});

test('carry-over refuses what it cannot match with certainty', () => {
    const twoDocuments = [
        citation({document: true, title: 'a.pdf', citeId: 'D1'}),
        citation({document: true, title: 'b.pdf', citeId: 'D1'})
    ];
    const sameDocument = [
        citation({document: true, title: 'Form.PDF', citeId: 'D1'}),
        citation({document: true, title: ' form.pdf ', citeId: 'D1'})
    ];

    // Ids were recorded per turn: one id naming two documents links to neither.
    assert.deepEqual(carryOverDocumentCitations('Claim [[D1]].', [], twoDocuments, sequencedIdentifier()), []);
    // Nothing earlier, or nothing earlier under that id.
    assert.deepEqual(carryOverDocumentCitations('Claim [[D1]].', [], [], sequencedIdentifier()), []);
    assert.deepEqual(carryOverDocumentCitations('Claim [[Q7KMD1]].', [], sameDocument, sequencedIdentifier()), []);
    // The answer's own citation already explains the marker.
    const own = [citation({document: true, title: 'Form.pdf', citeId: 'D1', identifier: 'doc-1'})];
    assert.deepEqual(carryOverDocumentCitations('Claim [[D1]].', own, sameDocument, sequencedIdentifier()), []);
    // Only citeId markers travel between answers.
    assert.deepEqual(carryOverDocumentCitations('Claim [[Form.pdf]].', [], sameDocument, sequencedIdentifier()), []);
    // Code is content, not a citation.
    assert.deepEqual(carryOverDocumentCitations('```\n[[D1]]\n```', [], sameDocument, sequencedIdentifier()), []);

    // One document once, however many markers repeat it.
    assert.equal(carryOverDocumentCitations('[[D1]] and [[D1]]', [], sameDocument, sequencedIdentifier()).length, 1);
});

test('carry-over also spots a bracket-less id', () => {
    const earlier = [citation({document: true, title: 'Form.pdf', citeId: '75RHD2'})];

    assert.equal(carryOverDocumentCitations('Dem Dokument `75RHD2` nach …', [], earlier, sequencedIdentifier()).length, 1);
    assert.equal(carryOverDocumentCitations('Dem Dokument 75RHD2 nach …', [], earlier, sequencedIdentifier()).length, 1);
    // Unknown ids and untagged ones without brackets name nothing.
    assert.equal(carryOverDocumentCitations('Dem Dokument 75RHD9 nach …', [], earlier, sequencedIdentifier()).length, 0);
    const legacy = [citation({document: true, title: 'Form.pdf', citeId: 'D1'})];
    assert.equal(carryOverDocumentCitations('Kapitel D1', [], legacy, sequencedIdentifier()).length, 0);
});

test('plain-text form names the document where the chat shows a chip', () => {
    const own = [citation({document: true, title: 'Form.pdf', citeId: 'AB12D1'})];

    assert.equal(rewriteDocumentCitationMarkersForText('See [[AB12D1]] here.', own, []), 'See [Form.pdf] here.');

    // Stale markers resolve against earlier answers the same way, or are dropped.
    const earlier = [citation({document: true, title: 'Form.pdf', citeId: 'D1'})];
    assert.equal(rewriteDocumentCitationMarkersForText('Please provide [[D1]]:', [], earlier), 'Please provide [Form.pdf]:');
    assert.equal(rewriteDocumentCitationMarkersForText('Please provide [[D1]]:', [], []), 'Please provide:');

    // Everything else degrades exactly as in the chat.
    const bash = 'Run `[[ -f "$x" ]] && echo ok` or:\n\n```bash\nif [[ -f "$HOME/.profile" ]]; then\n  source "$HOME/.profile"\nfi\n```';
    assert.equal(rewriteDocumentCitationMarkersForText(bash, [], []), bash);
    assert.equal(rewriteDocumentCitationMarkersForText('[[package]]', [], []), '[[package]]');
    assert.equal(rewriteDocumentCitationMarkersForText('[[report.pdf]]', [], []), '[[report.pdf]]');
    // A dropped citeId leaves neighbouring `[[…]]` alone, here as in the chat.
    assert.equal(rewriteDocumentCitationMarkersForText('[[package]] and [[D1]]', [], []), '[[package]] and');
    // The bracket-less forms read the same way as their markers.
    assert.equal(rewriteDocumentCitationMarkersForText('Dem Dokument `AB12D1` nach …', own, []), 'Dem Dokument [Form.pdf] nach …');
    assert.equal(rewriteDocumentCitationMarkersForText('Dem Dokument AB12D1 nach …', own, []), 'Dem Dokument [Form.pdf] nach …');
    assert.equal(rewriteDocumentCitationMarkersForText('Claim [[unknown.pdf]].', own, []), 'Claim [unknown.pdf].');
});
