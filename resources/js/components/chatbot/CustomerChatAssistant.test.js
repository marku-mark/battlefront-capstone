import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';
import { compileScript, parse } from '@vue/compiler-sfc';
import { quickQuestions } from './quickQuestions.js';
import { readChatTranscript, safePresentation, writeChatTranscript } from './chatContextStorage.js';
import { reactive, watch, nextTick } from 'vue';

const source = readFileSync(
    new URL('./CustomerChatAssistant.vue', import.meta.url),
    'utf8',
);
const { descriptor } = parse(source);
const script = compileScript(descriptor, { id: 'chatbot-composer-test' });
const handler = script.scriptSetupAst.find(
    (node) =>
        node.type === 'FunctionDeclaration' &&
        node.id.name === 'handleComposerKeydown',
);
const handlerSource = descriptor.scriptSetup.content.slice(
    handler.start,
    handler.end,
);

test('product navigation minimizes chat without moving focus back to the launcher', () => {
    const component = compileScript(descriptor, { id: 'chatbot-navigation', inlineTemplate: true });
    assert.equal(component.content.match(/"on-start": minimizePanel/g)?.length, 2);
    assert.match(component.content, /"on-start": action.kind === 'product' \? minimizePanel : undefined/);

    const minimize = script.scriptSetupAst.find(
        (node) => node.type === 'FunctionDeclaration' && node.id.name === 'minimizePanel',
    );
    const context = {
        conversation: { value: { scrollTop: 135 } },
        isOpen: { value: true },
        savedScrollTop: 0,
    };
    runInNewContext(
        descriptor.scriptSetup.content.slice(minimize.start, minimize.end) + '\nminimizePanel()',
        context,
    );
    assert.equal(context.isOpen.value, false);
    assert.equal(context.savedScrollTop, 135);
});

test('ordinary Inertia visits retain history while identity changes reset it', async () => {
    const identityWatch = script.scriptSetupAst.find(
        (node) =>
            node.type === 'ExpressionStatement' &&
            node.expression?.callee?.name === 'watch' &&
            node.expression.arguments[1]?.name === 'startNewChat',
    );
    const page = reactive({
        props: { auth: { user: null }, chatbotMemory: { identity: 'guest-a' } },
    });
    let resets = 0;
    const stop = runInNewContext(
        descriptor.scriptSetup.content
            .slice(identityWatch.start, identityWatch.end)
            .replace(/;$/, ''),
        {
            watch,
            page,
            startNewChat: () => {
                resets++;
            },
        },
    );
    page.props = {
        auth: { user: null },
        chatbotMemory: { identity: 'guest-a' },
    };
    await nextTick();
    assert.equal(resets, 0);
    page.props = {
        auth: { user: { id: 7 } },
        chatbotMemory: { identity: 'customer-b' },
    };
    await nextTick();
    assert.equal(resets, 1);
    stop();
});

function functionSource(name) {
    const declaration = script.scriptSetupAst.find(
        (node) => node.type === 'FunctionDeclaration' && node.id.name === name,
    );
    return descriptor.scriptSetup.content.slice(
        declaration.start,
        declaration.end,
    );
}

test('a damaged multipart reply falls back to readable message text', () => {
    const paragraphs = runInNewContext('(' + functionSource('messageParagraphs') + ')');
    const presentation = safePresentation({ intro: '', sections: [{ heading: 'Invalid' }] });

    assert.equal(presentation.sections, undefined);
    assert.equal(paragraphs({ presentation, content: 'Readable fallback.' })[0].text, 'Readable fallback.');
});

test('product presentation distinguishes unknown prices from a verified zero', () => {
    const products = [null, '', '0.00'].map((price, index) => ({
        id: index + 1,
        name: 'Catalog product',
        stock: 'In stock',
        price,
        unavailable_price: 'Walay kumpirmadong presyo',
    }));
    const presentation = safePresentation({ intro: 'Catalog reply', products });

    assert.deepEqual(presentation.products.map((product) => product.price), [null, null, 0]);
    assert.equal(presentation.products[0].unavailable_price, 'Walay kumpirmadong presyo');
});

test('slow requests show waiting feedback after five seconds and clear it on completion', () => {
    const pendingWatch = script.scriptSetupAst.find((node) =>
        node.type === 'ExpressionStatement' && node.expression?.callee?.name === 'watch'
        && node.expression.arguments[0]?.name === 'pendingMessage');
    let callback;
    let fire;
    const waitingLonger = { value: false };
    runInNewContext(descriptor.scriptSetup.content.slice(pendingWatch.start, pendingWatch.end), {
        pendingMessage: {}, waitingLonger, waitingTimer: null,
        watch: (_, handler) => { callback = handler; },
        clearTimeout: () => { fire = null; },
        setTimeout: (handler, delay) => { assert.equal(delay, 5000); fire = handler; return 1; },
    });
    callback('mouse');
    assert.equal(waitingLonger.value, false);
    fire();
    assert.equal(waitingLonger.value, true);
    callback('');
    assert.equal(waitingLonger.value, false);
    assert.equal(fire, null);
});

test('a pending submission prevents another request even before processing updates', async () => {
    let sent = 0;
    await runInNewContext(`(${functionSource('submitMessage')})`, {
        inquiry: { processing: false, post: () => { sent++; } },
        pendingMessage: { value: 'mouse' },
    })();
    assert.equal(sent, 0);
});

test('New chat clears transcript, token, errors and saved reading position', () => {
    const context = {
        clearChatContext() {},
        clearChatTranscript() {},
        clearTimeout() {},
        expiryTimer: null,
        transcriptExpiresAt: 0,
        contextStorage: () => null,
        conversationVersion: 1,
        quickMenu: { value: 'main' },
        showQuickQuestions: { value: true },
        savedScrollTop: 500,
        readerScrolledBack: true,
        messages: { value: [{ content: 'old reply' }] },
        inquiry: {
            message: 'old question',
            context_token: 'old-token',
            clearErrors() {},
        },
        inputError: { value: 'error' },
        requestError: { value: 'error' },
        pendingMessage: { value: 'pending' },
    };
    runInNewContext(
        `${functionSource('startNewChat')}; startNewChat();`,
        context,
    );
    assert.equal(context.messages.value.length, 0);
    assert.equal(context.inquiry.context_token, null);
    assert.equal(context.inquiry.message, '');
    assert.equal(context.requestError.value, '');
    assert.equal(context.pendingMessage.value, '');
    assert.equal(context.conversationVersion, 2);
    assert.equal(context.savedScrollTop, 0);
});

for (const failure of [false, true]) {
    test(`late ${failure ? 'errors' : 'replies'} cannot enter a reset conversation`, async () => {
        let finish;
        const response = new Promise((resolve, reject) => {
            finish = failure ? reject : resolve;
        });
        const context = {
            transcriptExpiresAt: 0,
            scheduleExpiry() {},
            safePresentation,
            conversationVersion: 1,
            quickMenu: { value: 'main' },
            showQuickQuestions: { value: true },
            nextMessageId: 1,
            readerScrolledBack: false,
            messages: { value: [] },
            pendingMessage: { value: '' },
            inputError: { value: '' },
            requestError: { value: '' },
            inquiry: {
                processing: false,
                message: 'monitor',
                clearErrors() {},
                post: () => response,
            },
            setTimeout,
            clearTimeout,
            scrollToLatest() {},
            persistContext() {},
            showReply() {},
            ChatbotController: { store: { url: () => '/chatbot' } },
        };
        const submit = runInNewContext(
            `(${functionSource('submitMessage')})`,
            context,
        );
        const request = submit();
        context.conversationVersion++;
        context.pendingMessage.value = '';
        finish(
            failure
                ? new Error('old request')
                : { message: 'old reply', context_token: 'old-token' },
        );
        await request;
        assert.equal(context.messages.value.length, 0);
        assert.equal(context.requestError.value, '');
        assert.equal(context.pendingMessage.value, '');
    });
}

test('category shortcuts navigate without submitting and processing blocks clicks', async () => {
    const submissions = [];
    const context = {
        inquiry: { processing: false },
        quickMenu: { value: 'main' },
        submitMessage: (question) => submissions.push(question),
    };
    const choose = runInNewContext(
        `(${functionSource('chooseQuickQuestion')})`,
        context,
    );
    await choose(quickQuestions.main.find((item) => item.menu === 'builder'));
    assert.equal(context.quickMenu.value, 'builder');
    assert.equal(submissions.length, 0);
    await choose(quickQuestions.builder[0]);
    assert.equal(submissions[0], 'How do I use PC Builder?');
    context.inquiry.processing = true;
    await choose(quickQuestions.builder[1]);
    assert.equal(submissions.length, 1);
});

for (const succeeds of [true, false]) {
    test(`quick question preserves draft and ${succeeds ? 'uses new' : 'restores old'} context`, async () => {
        let sent;
        const context = {
            transcriptExpiresAt: 0,
            scheduleExpiry() {},
            safePresentation,
            conversationVersion: 1,
            nextMessageId: 1,
            readerScrolledBack: false,
            messages: { value: [] },
            pendingMessage: { value: '' },
            inputError: { value: '' },
            requestError: { value: '' },
            showQuickQuestions: { value: true },
            inquiry: {
                processing: false,
                message: 'Unfinished question',
                context_token: 'old-token',
                clearErrors() {},
                post() {
                    sent = { message: this.message, token: this.context_token };
                    if (!succeeds) throw new Error('offline');
                    return {
                        message: 'Approved guidance.',
                        source: 'fallback',
                        context_token: 'new-token',
                    };
                },
            },
            setTimeout,
            clearTimeout,
            scrollToLatest() {},
            persistContext() {},
            showReply() {},
            ChatbotController: { store: { url: () => '/chatbot' } },
        };
        await runInNewContext(
            `(${functionSource('submitMessage')})`,
            context,
        )('What payment methods can I use?');
        assert.deepEqual(sent, {
            message: 'What payment methods can I use?',
            token: null,
        });
        assert.equal(context.inquiry.message, 'Unfinished question');
        assert.equal(
            context.inquiry.context_token,
            succeeds ? 'new-token' : 'old-token',
        );
        assert.equal(context.messages.value.length, succeeds ? 2 : 0);
        assert.equal(context.showQuickQuestions.value, !succeeds);
    });
}

test('an earlier choice sends its saved context while a rejected choice preserves the current topic and draft', async () => {
    const requestError = { value: '' };
    const context = {
        transcriptExpiresAt: 0,
        scheduleExpiry() {},
        conversationVersion: 1,
        messages: { value: [] },
        pendingMessage: { value: '' },
        inputError: { value: '' },
        requestError,
        inquiry: {
            message: 'Unfinished SSD question',
            context_token: 'current-ssd',
            clearErrors() {},
            post(url, callbacks) {
                assert.equal(this.message, 'Bisan ano nga presyo');
                assert.equal(this.context_token, 'current-ssd');
                assert.equal(this.choice_token, 'earlier-ram');
                callbacks.onError({ choice_token: 'Ask your question again.' });
            },
        },
        setTimeout,
        clearTimeout,
        scrollToLatest() {},
        ChatbotController: { store: { url: () => '/chatbot' } },
    };
    await runInNewContext(`(${functionSource('submitMessage')})`, context)(
        'Bisan ano nga presyo', false, 'earlier-ram',
    );
    assert.equal(context.inquiry.context_token, 'current-ssd');
    assert.equal(context.inquiry.message, 'Unfinished SSD question');
    assert.equal(context.inquiry.choice_token, null);
    assert.equal(requestError.value, 'This follow-up is no longer available. Please ask your question again.');
    assert.equal(context.messages.value.length, 0);
});

for (const [name, event, shouldSubmit] of [
    ['Enter submits instead of inserting a new line', { key: 'Enter' }, true],
    [
        'Shift+Enter inserts a new line without submitting',
        { key: 'Enter', shiftKey: true },
        false,
    ],
    ['Ctrl+Enter still submits', { key: 'Enter', ctrlKey: true }, true],
    [
        'Enter during text composition does not submit',
        { key: 'Enter', isComposing: true },
        false,
    ],
    ['other keys keep their normal behavior', { key: 'a' }, false],
]) {
    test(name, () => {
        let submissions = 0;
        let prevented = false;
        const handleKeydown = runInNewContext(`(${handlerSource})`, {
            submitMessage: () => {
                submissions++;
            },
        });

        handleKeydown({
            ...event,
            preventDefault: () => {
                prevented = true;
            },
        });

        assert.equal(submissions, shouldSubmit ? 1 : 0);
        assert.equal(prevented, shouldSubmit);
    });
}
import { compileTemplate } from '@vue/compiler-sfc';

test('product cards compile with escaped Vue text and route helpers', () => {
    const compiled = compileTemplate({
        source: descriptor.template.content,
        filename: 'CustomerChatAssistant.vue',
        id: 'chatbot-cards',
    });
    assert.deepEqual(compiled.errors, []);
    assert.ok(compiled.code.includes('ProductCatalogController.show.url'));
    assert.ok(compiled.code.includes('toDisplayString(product.name)'));
    assert.ok(!compiled.code.includes('innerHTML'));
});

test('incoming and restored replies keep ordinary prose outside bullet lists', () => {
    const blocks = runInNewContext('(' + functionSource('messageTextBlocks') + ')');
    const paragraphs = runInNewContext('(' + functionSource('messageParagraphs') + ')');
    const presentation = {
        intro: 'Check both requirements:\r\n- Socket\r\n- BIOS\r\nAsk before buying.',
    };
    const incoming = { role: 'assistant', retain: true, content: presentation.intro, presentation };
    const values = new Map();
    const storage = {
        getItem: (key) => values.get(key),
        setItem: (key, value) => values.set(key, value),
        removeItem: (key) => values.delete(key),
    };
    const now = Date.now();
    writeChatTranscript(storage, 'guest-a', { messages: [incoming] }, now + 60_000);
    const [restored] = readChatTranscript(storage, 'guest-a', now).messages;

    for (const reply of [incoming, restored]) {
        const [paragraph] = paragraphs(reply);
        assert.deepEqual(JSON.parse(JSON.stringify(blocks(paragraph.text))), [
            { list: false, lines: ['Check both requirements:'] },
            { list: true, lines: ['Socket', 'BIOS'] },
            { list: false, lines: ['Ask before buying.'] },
        ]);
    }
    assert.match(descriptor.template.content, /messageTextBlocks\(entry\.text\)[\s\S]*?<ul v-if="block\.list"[\s\S]*?<p v-else/);
});

test('product links follow their full descriptions without duplicating the bottom link list', () => {
    const context = {};
    runInNewContext(`${functionSource('messageParagraphs')}; ${functionSource('remainingActions')}; this.paragraphs = messageParagraphs; this.remaining = remainingActions;`, context);
    for (const stock of ['Low stock at Sagay', 'Kaunti na lang ang stock sa Sagay', 'Gamay na lang ang stock sa Sagay', 'Diutay na lang ang stock sa Sagay']) {
        const first = { kind: 'product', id: 7, label: 'BIOSTAR H610M Motherboard' };
        const second = { kind: 'product', id: 8, label: 'Atlas SSD' };
        const browse = { kind: 'catalog', label: 'Browse products' };
        const message = { presentation: {
            intro: `Here are BIOSTAR H610M Motherboard and Atlas SSD.\n\nBIOSTAR H610M Motherboard — PHP 3,600.00. ${stock}.\n\nAtlas SSD — PHP 1,000.00.`,
            actions: [first, second, browse],
        } };
        const paragraphs = context.paragraphs(message);
        assert.equal(paragraphs[0].actions.length, 0);
        assert.equal(paragraphs[1].text, `BIOSTAR H610M Motherboard — PHP 3,600.00. ${stock}.`);
        assert.equal(paragraphs[1].actions[0], first);
        assert.equal(paragraphs[2].actions[0], second);
        assert.equal(context.remaining(message).length, 1);
        assert.equal(context.remaining(message)[0], browse);
    }
    assert.equal(context.paragraphs({ content: 'Hello' })[0].text, 'Hello');
    assert.equal(context.paragraphs({ content: 'Full multipart reply', presentation: { intro: '' } }, true).length, 0);
    assert.equal(context.remaining({ presentation: {
        intro: 'Matching RAM',
        query: 'RAM',
        actions: [{ kind: 'catalog', query: 'RAM' }],
    } }).length, 0);
    const compact = context.paragraphs({ presentation: {
        intro: 'PRINTER CANON PIXMA E410.\nPresyo: PHP 3,900.00.\nStock sa Sagay: 1 ang available.\n\nPRINTER EPSON ECOTANK L121.\nPresyo: PHP 5,495.00.\nStock sa Sagay: 17 ang available.',
        actions: [
            { kind: 'product', id: 1, label: 'PRINTER CANON PIXMA E410' },
            { kind: 'product', id: 2, label: 'PRINTER EPSON ECOTANK L121' },
        ],
    } });
    assert.equal(compact.length, 2);
    assert.equal(compact[0].actions[0].id, 1);
    assert.equal(compact[1].actions[0].id, 2);
    const separated = context.paragraphs({ presentation: {
        intro: 'PRINTER CANON PIXMA E410.\n\nPresyo: PHP 3,900.00.\n\nStock sa Sagay: 1 ang available.\n\nPRINTER EPSON ECOTANK L121.\n\nPresyo: PHP 5,495.00.\n\nStock sa Sagay: 17 ang available.',
        actions: [
            { kind: 'product', id: 1, label: 'PRINTER CANON PIXMA E410' },
            { kind: 'product', id: 2, label: 'PRINTER EPSON ECOTANK L121' },
        ],
    } });
    assert.equal(separated.length, 2);
    assert.equal(separated[0].text, 'PRINTER CANON PIXMA E410.\nPresyo: PHP 3,900.00.\nStock sa Sagay: 1 ang available.');
    assert.equal(separated[0].actions[0].id, 1);
    assert.equal(separated[1].actions[0].id, 2);
    const repeated = context.paragraphs({ presentation: {
        intro: 'PRINTER CANON PIXMA E410.\n\nPRINTER CANON PIXMA E410\n\nPresyo: PHP 3,900.00.\n\nStock sa Sagay: 1 ang available.\n\nPRINTER EPSON ECOTANK L121.\n\nPresyo: PHP 5,495.00.',
        actions: [
            { kind: 'product', id: 1, label: 'PRINTER CANON PIXMA E410' },
            { kind: 'product', id: 2, label: 'PRINTER EPSON ECOTANK L121' },
        ],
    } });
    assert.equal(repeated.length, 2);
    assert.equal(repeated[0].actions[0].id, 1);
    assert.match(descriptor.template.content, /v-for="action in entry.actions"[\s\S]*?>Link: <Link[\s\S]*?\{\{ action.view_label/);
    const url = runInNewContext(`(${functionSource('actionUrl')})`, {
        ProductCatalogController: { show: { url: (id) => `/products/${id}` } },
    });
    for (const name of ['Atlas SSD', 'Produkto', 'Mga produkto', '<script>']) {
        assert.equal(url({ kind: 'product', id: 7, label: name }), '/products/7');
    }
    assert.equal(url({ kind: 'product', id: -1 }), null);
});

test('catalog actions open the full catalog when no search query is supplied', () => {
    const url = runInNewContext(`(${functionSource('actionUrl')})`, {
        ProductCatalogController: { index: { url: (options) =>
            options ? `/products?${new URLSearchParams(options.query)}` : '/products',
        } },
    });

    assert.equal(url({ kind: 'catalog', query: '' }), '/products');
    assert.equal(url({ kind: 'catalog', query: 'monitor' }), '/products?q=monitor');
});

test('structured product cards own product links and prose never becomes inferred English fields', () => {
    const context = {};
    runInNewContext(`${functionSource('messageParagraphs')}; ${functionSource('remainingActions')}; this.paragraphs = messageParagraphs; this.remaining = remainingActions;`, context);
    const product = { kind: 'product', id: 7, label: 'Atlas Router' };
    const browse = { kind: 'catalog', label: 'Tan-awa ang mga produkto' };
    const intro = 'Atlas Router — PHP 850.00, may yara 3 ka stock.';
    const message = { presentation: { intro, products: [{ id: 7, name: 'Atlas Router' }], actions: [product, browse] } };

    const paragraphs = context.paragraphs(message);

    assert.equal(paragraphs[0].text, intro);
    assert.equal(paragraphs[0].actions.length, 0);
    assert.equal(context.remaining(message).length, 1);
    assert.equal(context.remaining(message)[0], browse);
    const reasoning = 'Atlas Router costs PHP 850.00 less. Performance cannot be inferred from price.';
    assert.equal(context.paragraphs({ presentation: { intro: reasoning, actions: [product] } })[0].text, reasoning);
});

test('product cards keep the four labeled fields together before the demo notice', () => {
    const card = descriptor.template.content.match(/v-for="product in section.products"[\s\S]*?{{ product.notice }}/)?.[0];
    assert.ok(card);
    assert.match(card, /product\.labels\?\.name[\s\S]*product\.labels\?\.price[\s\S]*product\.labels\?\.stock[\s\S]*Link:<\/strong>[\s\S]*ProductCatalogController\.show\.url\(product\.id\)[\s\S]*product\.labels\?\.view[\s\S]*v-if="product.notice"/);
    assert.match(card, /<Link\s+v-if="product\.link_available !== false"[\s\S]*<\/Link><template v-else>/);
    const restored = safePresentation({ intro: 'No stock.', products: [{ id: 7, name: 'Atlas Monitor', stock: 'Out of stock', link_available: false }] });
    assert.equal(restored.products[0].link_available, false);
});

test('each multipart section exposes its own catalog destination', () => {
    const section = {
        intro: 'Here are matching monitors.',
        products: [{ id: 7, name: 'Atlas Monitor', stock: 'In stock', price: 2500 }],
        actions: [
            { kind: 'product', id: 7, label: 'Atlas Monitor' },
            { kind: 'catalog', query: 'monitor', label: 'Browse matching products' },
        ],
    };
    const context = {};
    runInNewContext(functionSource('messageParagraphs') + '; ' + functionSource('remainingActions') + '; this.remaining = remainingActions;', context);
    const actions = context.remaining({ presentation: section }, true);
    assert.equal(actions.length, 1);
    assert.equal(actions[0].query, 'monitor');
    assert.match(descriptor.template.content, /remainingActions\(\{ \.\.\.message, presentation: section \}/);
});

test("timeout preserves question and rejects a late response", async () => {
let timeout;
        let finish;
        const response = new Promise((resolve) => {
            finish = resolve;
        });
        const context = {
            transcriptExpiresAt: 0,
            scheduleExpiry() {},
            safePresentation,
            conversationVersion: 1,
            quickMenu: { value: 'main' },
            showQuickQuestions: { value: true },
            nextMessageId: 1,
            readerScrolledBack: false,
            messages: { value: [] },
            pendingMessage: { value: '' },
            inputError: { value: '' },
            requestError: { value: '' },
            inquiry: {
                processing: false,
                message: 'monitor',
                clearErrors() {},
                cancel() {},
                post: () => response,
            },
            setTimeout(callback, delay) { assert.equal(delay, 30000); timeout = callback; return 1; },
            clearTimeout() {},
            scrollToLatest() {},
            persistContext() {},
            showReply() {},
            ChatbotController: { store: { url: () => '/chatbot' } },
        };
        const submit = runInNewContext(
            `(${functionSource('submitMessage')})`,
            context,
        );
        const request = submit();
        timeout();
        finish({ message: "late", context_token: "late" });
        await request;
        assert.equal(context.messages.value.length, 0);
        assert.match(context.requestError.value, /taking too long/);
        const declaration = script.scriptSetupAst
            .flatMap((node) => node.declarations ?? [])
            .find((node) => node.id.name === 'visibleMessages');
        const visibleMessages = runInNewContext(
            descriptor.scriptSetup.content.slice(declaration.init.start, declaration.init.end),
            { ...context, computed: (get) => ({ value: get() }) },
        );
        assert.equal(visibleMessages.value.length, 1);
        assert.equal(visibleMessages.value[0].role, 'assistant');
        assert.equal(visibleMessages.value[0].presentation.intro, context.requestError.value);
        assert.match(descriptor.template.content, /v-for="message in visibleMessages"/);
        assert.equal(context.inquiry.message, 'monitor');
        assert.equal(context.pendingMessage.value, '');
});
