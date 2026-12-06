import assert from 'node:assert/strict';
import test from 'node:test';
import {
    clearChatContext,
    readChatContext,
    writeChatContext,
    readChatTranscript,
    writeChatTranscript,
    safePresentation,
} from './chatContextStorage.js';

test('write and restore discard sensitive exchanges with an incorrect retention marker', () => {
    const browser = storage();
    const now = Date.now();
    const expiresAt = now + 60_000;
    const safe = [
        { role: 'customer', content: 'Do you have DDR5 6000 MHz under PHP 5000?', retain: true },
        { role: 'assistant', content: 'Contact store@example.test.', retain: true },
    ];
    const messages = [
        ...safe,
        ...['My OTP is 123456', 'Ang akong ngalan kay Sample', 'Ano ang status ng BF-123?', 'Card number: 1234 5678 1234 5678']
            .flatMap((content) => [
                { role: 'customer', content, retain: true },
                { role: 'assistant', content: 'Private reply', retain: true },
            ]),
    ];
    writeChatTranscript(browser, 'guest-a', { messages }, expiresAt);
    const key = 'battlefront_chat_transcript';
    assert.deepEqual(JSON.parse(browser.getItem(key)).messages, safe);

    browser.setItem(key, JSON.stringify({ version: 2, identity: 'guest-a', expiresAt, messages }));
    writeChatContext(browser, 'guest-a', 'earlier-token', now);
    const restored = readChatTranscript(browser, 'guest-a', now);
    assert.deepEqual(restored.messages.map(({ content }) => content), safe.map(({ content }) => content));
    assert.equal(restored.expiresAt, expiresAt);
    assert.deepEqual(JSON.parse(browser.getItem(key)).messages, safe);
    assert.equal(readChatContext(browser, 'guest-a', now), null);
});

test('transcript restores classified replies within their identity and original expiry', () => {
    const browser = storage();
    const now = Date.now();
    writeChatTranscript(
        browser,
        'guest-a',
        {
            messages: [{ role: 'assistant', content: 'Hello', retain: true }],
            draft: 'SSD',
            isOpen: true,
        },
        now + 60000,
    );
    assert.equal(readChatTranscript(browser, 'guest-a', now).messages[0].content, 'Hello');
    assert.equal(readChatTranscript(browser, 'guest-a', now).draft, undefined);
    assert.equal(readChatTranscript(browser, 'guest-a', now + 60000), null);
    writeChatTranscript(
        browser,
        'guest-a',
        { messages: [], draft: '' },
        now + 60000,
    );
    assert.equal(readChatTranscript(browser, 'customer-b', now), null);
});

test('clarification metadata survives sanitization without treating filter controls as questions', () => {
    assert.equal(safePresentation({ intro: 'Products', clarification: false, choices: [{ label: 'Any price', question: 'Any price' }] }).clarification, false);
    assert.equal(safePresentation({ intro: 'Which product?', clarification: true }).clarification, true);
    assert.equal(safePresentation({ intro: 'Products', clarification: 'yes' }).clarification, false);
});

test('unsafe actions and malformed presentation arrays are discarded', () => {
    const presentation = safePresentation({
        intro: '<script>unsafe</script>',
        products: {},
        actions: [{ kind: 'url', label: 'Click', url: 'javascript:alert(1)' }],
        choices: null,
    });
    assert.equal(presentation.intro, '<script>unsafe</script>');
    assert.deepEqual(presentation.actions, []);
    assert.deepEqual(presentation.products, []);
    assert.deepEqual(presentation.choices, []);
});

test('restored searches with no results expose one unfiltered catalog link', () => {
    const browser = storage();
    const now = Date.now();
    const browse = { kind: 'catalog', label: 'Tan-awa ang mga produkto', query: 'monitor' };
    const branches = { kind: 'branches', label: 'Tan-awa ang mga branch' };
    browser.setItem('battlefront_chat_transcript', JSON.stringify({
        version: 2,
        identity: 'guest',
        expiresAt: now + 60000,
        messages: [{
            role: 'assistant', content: 'Walay monitor nga mohaom.', retain: true,
            presentation: {
                intro: 'Walay monitor nga mohaom.',
                query: 'monitor',
                actions: [browse, { ...browse, query: 'budget monitor' }, branches],
            },
        }],
    }));

    const presentation = readChatTranscript(browser, 'guest', now).messages[0].presentation;

    assert.equal(presentation.query, '');
    assert.deepEqual(presentation.actions, [{ ...browse, query: '' }, branches]);
});

test('multipart catalog links discard failed queries and retain successful section searches', () => {
    const result = safePresentation({
        intro: '',
        query: 'monitor',
        browse_label: 'Tan-awa ang mga produkto',
        sections: [
            { heading: 'Monitors', intro: 'No matching monitors.', query: 'monitor', browse_label: 'Tan-awa ang mga produkto' },
            { heading: 'Keyboards', intro: 'Matching keyboards.', query: 'keyboard', products: [
                { id: 7, name: 'Atlas Keyboard', stock: 'In stock' },
            ] },
        ],
    });

    const catalogAction = { kind: 'catalog', label: 'Tan-awa ang mga produkto', query: '' };
    assert.equal(result.query, '');
    assert.deepEqual(result.actions, [catalogAction]);
    assert.equal(result.sections[0].query, '');
    assert.deepEqual(result.sections[0].actions, [catalogAction]);
    assert.equal(result.sections[1].query, 'keyboard');
});

test('only complete server-approved exchanges survive a reload', () => {
    const browser = storage();
    const now = Date.now();
    writeChatTranscript(browser, 'customer-a', {
        messages: [
            { role: 'customer', content: 'My OTP is 123456', retain: false },
            { role: 'assistant', content: 'Private order BF-123', retain: false },
            { role: 'customer', content: 'Unclassified' },
            { role: 'customer', content: 'How do I contact the store?', retain: true },
            { role: 'assistant', content: 'Contact store@example.test.', retain: true },
        ],
        draft: 'password: sample123',
        pending: true,
        isOpen: true,
    }, now + 60000);

    const saved = readChatTranscript(browser, 'customer-a', now);
    assert.deepEqual(saved.messages.map(({ content }) => content), [
        'How do I contact the store?',
        'Contact store@example.test.',
    ]);
    assert.equal(saved.draft, undefined);
    assert.equal(saved.pending, undefined);
    assert.equal(saved.isOpen, true);
});

test('oversized and corrupted transcripts are cleared and denied storage remains optional', () => {
    const browser = storage();
    browser.setItem('battlefront_chat_transcript', '{bad json');
    assert.equal(readChatTranscript(browser, 'guest'), null);
    assert.equal(browser.entries.size, 0);
    const denied = {
        getItem() {
            throw new Error('denied');
        },
        setItem() {
            throw new Error('denied');
        },
        removeItem() {
            throw new Error('denied');
        },
    };
    assert.doesNotThrow(() =>
        writeChatTranscript(
            denied,
            'guest',
            { messages: [], draft: '' },
            Date.now() + 60000,
        ),
    );
    assert.equal(readChatTranscript(denied, 'guest'), null);
});

test('legacy transcript and continuation without server approval are cleared', () => {
    const browser = storage();
    const now = Date.now();
    browser.setItem('battlefront_chat_transcript', JSON.stringify({
        version: 1, identity: 'customer-a', expiresAt: now + 60000,
        messages: [{ role: 'assistant', content: 'Private payment status' }],
        draft: 'My delivery address is synthetic',
    }));
    browser.setItem('battlefront_chat_context', JSON.stringify({
        identity: 'customer-a', token: 'legacy-token', expiresAt: now + 60000,
    }));
    assert.equal(readChatTranscript(browser, 'customer-a', now), null);
    assert.equal(readChatContext(browser, 'customer-a', now), null);
    assert.equal(browser.entries.size, 0);
});

test('classified product and general support messages restore without draft text', () => {
    for (const question of ['DDR5 6000 MHz under PHP 5000', 'How do I reset my password?', 'Do you accept cards?', 'Atlas SSD 1TB']) {
        const browser = storage();
        const now = Date.now();
        writeChatTranscript(browser, 'guest', {
            messages: [{ role: 'customer', content: question, retain: true }], draft: question,
        }, now + 60000);
        const saved = readChatTranscript(browser, 'guest', now);
        assert.equal(saved.draft, undefined);
        assert.equal(saved.messages[0].content, question);
    }
});

function storage() {
    const entries = new Map();
    return {
        entries,
        getItem: (key) => entries.get(key) ?? null,
        setItem: (key, value) => entries.set(key, value),
        removeItem: (key) => entries.delete(key),
    };
}

test('reload restores only an opaque token for the same identity before expiry', () => {
    const browser = storage();
    writeChatContext(browser, 'session-a', 'encrypted-context', 1000);
    assert.equal(
        readChatContext(browser, 'session-a', 2000),
        'encrypted-context',
    );
    const saved = JSON.parse([...browser.entries.values()][0]);
    assert.deepEqual(Object.keys(saved), ['version', 'identity', 'token', 'expiresAt']);
    assert.equal(saved.expiresAt, 901000);
    assert.equal(readChatContext(browser, 'session-a', 901000), null);
    assert.equal(browser.entries.size, 0);
});

test('account changes and New chat remove the previous token', () => {
    const browser = storage();
    writeChatContext(browser, 'session-a', 'encrypted-context', 1000);
    assert.equal(readChatContext(browser, 'session-b', 1000), null);
    assert.equal(browser.entries.size, 0);
    writeChatContext(browser, 'session-b', 'new-context', 1000);
    clearChatContext(browser);
    assert.equal(readChatContext(browser, 'session-b', 1000), null);
});

test('disabled memory and invalid server tokens clear stored context', () => {
    for (const token of [null, '', 'x'.repeat(16385)]) {
        const browser = storage();
        writeChatContext(browser, 'session-a', 'encrypted-context', 1000);
        writeChatContext(browser, 'session-a', token, 1000);
        assert.equal(browser.entries.size, 0);
    }
    const browser = storage();
    writeChatContext(browser, 'session-a', 'encrypted-context', 1000);
    writeChatContext(browser, null, 'encrypted-context', 1000);
    assert.equal(browser.entries.size, 0);
});

test('corrupt storage and denied browser storage fail without breaking chat', () => {
    const browser = storage();
    browser.setItem('battlefront_chat_context', '{bad json');
    assert.equal(readChatContext(browser, 'session-a', 1000), null);
    const unavailable = {
        getItem() {
            throw new Error('denied');
        },
        setItem() {
            throw new Error('denied');
        },
        removeItem() {
            throw new Error('denied');
        },
    };
    assert.doesNotThrow(() =>
        writeChatContext(unavailable, 'session-a', 'token'),
    );
    assert.equal(readChatContext(unavailable, 'session-a'), null);
    assert.equal(readChatContext(null, 'session-a'), null);
});

test('multipart presentations retain bounded labeled product sections through sanitization', () => {
    const section = {
        heading: 'Keyboards', intro: '', products: [{
            id: 7, name: 'Example Keyboard', price: '900.00', stock: 'In stock at Sagay',
            labels: { name: 'Product name', price: 'Price', stock: 'Availability', view: 'View Product' },
            notice: 'Demo product for evaluation.',
        }],
        sections: [{ heading: 'Nested', intro: 'Not allowed' }],
    };
    const result = safePresentation({ intro: '', sections: [section, section, section, section] });
    assert.equal(result.sections.length, 3);
    assert.equal(result.sections[0].heading, 'Keyboards');
    assert.equal(result.sections[0].products[0].labels.price, 'Price');
    assert.equal(result.sections[0].products[0].labels.view, 'View Product');
    assert.equal(result.sections[0].products[0].notice, 'Demo product for evaluation.');
    assert.equal(result.sections[0].sections, undefined);
    assert.equal(safePresentation({ intro: 'Ordinary reply' }).sections, undefined);
});

test('transcript keeps a section choice token with its own original expiry', () => {
    const browser = storage();
    const now = Date.now();
    const originalExpiry = Math.floor(now / 1000) + 120;
    const section = {
        heading: 'Memory',
        intro: 'Matching RAM',
        choice_context: 'original-ram',
        choice_expires_at: originalExpiry,
        choices: [{ label: 'Any price', question: 'Any price' }],
    };
    writeChatTranscript(browser, 'guest-a', {
        messages: [{ role: 'assistant', content: 'Matches', retain: true, presentation: { intro: '', sections: [section] } }],
        draft: 'SSD',
    }, now + 60000);

    const restored = readChatTranscript(browser, 'guest-a', now).messages[0].presentation.sections[0];
    assert.equal(restored.choice_context, 'original-ram');
    assert.equal(restored.choice_expires_at, originalExpiry);
    assert.equal(restored.choices[0].question, 'Any price');
    assert.equal(safePresentation({ ...section, choice_context: 'x'.repeat(16385) }).choice_context, undefined);
});
