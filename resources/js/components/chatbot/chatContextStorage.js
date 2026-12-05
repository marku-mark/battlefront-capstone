const key = 'battlefront_chat_context';
const lifetime = 15 * 60 * 1000;
const transcriptKey = 'battlefront_chat_transcript';

export function safePresentation(value, nested = false) {
    if (!value || typeof value.intro !== 'string') return null;
    const text = (value) => typeof value === 'string' && value.length <= 12000;
    const sections = !nested && Array.isArray(value.sections)
        ? value.sections.slice(0, 3)
            .filter((section) => section && text(section.heading) && typeof section.intro === 'string')
            .map((section) => ({ ...safePresentation(section, true), heading: section.heading }))
        : [];
    const presentation = {
        ...(sections.length ? { sections } : {}),
        intro: value.intro.slice(0, 12000),
        browse_label: text(value.browse_label) ? value.browse_label : '',
        clarification: value.clarification === true,
        ...(typeof value.choice_context === 'string' && value.choice_context.length <= 16384
            && Number.isSafeInteger(value.choice_expires_at)
            ? { choice_context: value.choice_context, choice_expires_at: value.choice_expires_at }
            : {}),
        products: (Array.isArray(value.products) ? value.products : [])
            .filter(
                (product) =>
                    product &&
                    Number.isInteger(product.id) &&
                    product.id > 0 &&
                    text(product.name) &&
                    text(product.stock),
            )
            .map((product) => ({
                ...product,
                price: (typeof product.price === 'number'
                    || (typeof product.price === 'string' && product.price.trim() !== ''))
                    && Number.isFinite(Number(product.price)) ? Number(product.price) : null,
            }))
            .slice(0, 6),
        follow_up: text(value.follow_up) ? value.follow_up : '',
        query: text(value.query) ? value.query.slice(0, 200) : '',
        actions: (Array.isArray(value.actions) ? value.actions : [])
            .filter(
                (action) =>
                    action &&
                    [
                        'product',
                        'catalog',
                        'branches',
                        'orders',
                        'builder',
                        'login',
                    ].includes(action.kind) &&
                    text(action.label),
            )
            .slice(0, 8),
        choices: (Array.isArray(value.choices) ? value.choices : [])
            .filter(
                (choice) =>
                    choice &&
                    text(choice.label) &&
                    typeof choice.question === 'string' &&
                    choice.question.length <= 2000,
            )
            .slice(0, 6),
        facts: (Array.isArray(value.facts) ? value.facts : [])
            .filter((fact) => fact && text(fact.label) && text(fact.value))
            .slice(0, 8),
    };

    const hasProductResults = presentation.products.length || presentation.actions.some(
        (action) => action.kind === 'product' && Number.isInteger(action.id) && action.id > 0,
    );
    if (!hasProductResults) {
        const catalogAction = presentation.actions.find((action) => action.kind === 'catalog');
        if (catalogAction || presentation.query) {
            presentation.actions = [
                { kind: 'catalog', label: catalogAction?.label || presentation.browse_label || 'Browse products', query: '' },
                ...presentation.actions.filter((action) => action.kind !== 'catalog'),
            ].slice(0, 8);
            presentation.query = '';
        }
    }

    return presentation;
}

export function clearChatTranscript(storage) {
    try {
        storage?.removeItem(transcriptKey);
    } catch {
        // Browser storage is optional.
    }
}

export function readChatTranscript(storage, identity, now = Date.now()) {
    try {
        const raw = storage?.getItem(transcriptKey);
        if (!raw) return null;
        if (raw.length > 200000) throw new Error('oversized transcript');
        const saved = JSON.parse(raw);
        if (
            !identity ||
            saved.version !== 2 ||
            saved.identity !== identity ||
            !Number.isFinite(saved.expiresAt) ||
            saved.expiresAt <= now ||
            saved.expiresAt > now + lifetime ||
            !Array.isArray(saved.messages) ||
            saved.messages.length > 60 ||
            saved.messages.some(
                (message) =>
                    message.retain !== true ||
                    !['customer', 'assistant'].includes(message.role) ||
                    typeof message.content !== 'string' ||
                    message.content.length > 12000,
            )
        ) {
            throw new Error('invalid transcript');
        }
        saved.messages = saved.messages.map((message, index) => ({
            id: index + 1,
            retain: true,
            role: message.role,
            content: message.content,
            source: message.source === 'gemini' ? 'gemini' : 'fallback',
            presentation: safePresentation(message.presentation),
        }));
        return saved;
    } catch {
        clearChatTranscript(storage);
        return null;
    }
}

export function writeChatTranscript(storage, identity, snapshot, expiresAt) {
    try {
        if (
            !identity ||
            !Number.isFinite(expiresAt) ||
            expiresAt <= Date.now()
        ) {
            clearChatTranscript(storage);
            return;
        }
        const messages = snapshot.messages.filter((message) => message.retain === true).slice(-60);
        const payload = {
            messages,
            isOpen: snapshot.isOpen === true,
            scrollTop: snapshot.scrollTop,
            version: 2,
            identity,
            expiresAt,
        };
        let saved = JSON.stringify(payload);
        while (saved.length > 200000 && messages.length > 2) {
            messages.splice(0, messages[0].role === 'customer' && messages[1].role === 'assistant' ? 2 : 1);
            saved = JSON.stringify(payload);
        }
        if (saved.length > 200000) {
            clearChatTranscript(storage);
            return;
        }
        storage?.setItem(transcriptKey, saved);
    } catch {
        clearChatTranscript(storage);
    }
}

export function clearChatContext(storage) {
    try {
        storage?.removeItem(key);
    } catch {
        // Storage can be disabled by the browser; current-page chat still works.
    }
}

export function readChatContext(storage, identity, now = Date.now()) {
    try {
        const saved = JSON.parse(storage?.getItem(key) ?? 'null');
        if (
            !identity ||
            saved?.version !== 2 ||
            saved.identity !== identity ||
            typeof saved.token !== 'string' ||
            !saved.token ||
            saved.token.length > 16384 ||
            !Number.isFinite(saved.expiresAt) ||
            saved.expiresAt <= now ||
            saved.expiresAt > now + lifetime
        ) {
            clearChatContext(storage);
            return null;
        }
        return saved.token;
    } catch {
        clearChatContext(storage);
        return null;
    }
}

export function writeChatContext(storage, identity, token, now = Date.now()) {
    if (
        !identity ||
        typeof token !== 'string' ||
        !token ||
        token.length > 16384
    ) {
        clearChatContext(storage);
        return;
    }
    try {
        storage?.setItem(
            key,
            JSON.stringify({ version: 2, identity, token, expiresAt: now + lifetime }),
        );
    } catch {
        clearChatContext(storage);
    }
}
