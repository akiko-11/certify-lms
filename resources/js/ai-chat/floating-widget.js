import { AiChatClient, describeSendError } from './chat-client.js';
import { escapeHtml } from './message-renderer.js';
import { renderMarkdown } from './markdown.js';

/**
 * フローティング AI 相談ウィジェット (受講生 + 受講中限定で全画面右下に常駐)。
 *
 * - FAB クリックでパネルを開閉、sessionStorage で状態保持
 * - data-section-id があれば「教材コンテキスト」付きで会話を作成 / 再開
 * - 教材以外では「全般相談」モード
 * - 「フル画面で開く」ボタンで /ai-chat/conversations/{id} に遷移
 * - Esc キーでパネルを閉じる、aria-modal トグル (NFR-ai-chat-007)
 * - 入力 → 送信で POST /ai-chat/conversations/{id}/messages、応答を逐次バブル表示
 */

export function initAiChatWidget() {
    const widget = document.querySelector('[data-ai-chat-widget]');
    if (!widget) return;

    const fab = widget.querySelector('[data-ai-chat-fab]');
    const panel = widget.querySelector('[data-ai-chat-panel]');
    const closeBtn = widget.querySelector('[data-ai-chat-close]');
    const fullscreenBtn = widget.querySelector('[data-ai-chat-fullscreen]');
    const input = widget.querySelector('[data-ai-chat-widget-input]');
    const sendBtn = widget.querySelector('[data-ai-chat-widget-send]');
    const messagesEl = widget.querySelector('[data-ai-chat-messages]');

    if (!fab || !panel || !messagesEl) return;

    const sectionId = widget.dataset.sectionId || null;
    const storeUrl = widget.dataset.storeUrl;
    const fullscreenBase = widget.dataset.fullscreenBaseUrl;

    const scope = 'certify.aichat.' + widget.dataset.userId;
    const STORAGE_OPEN = scope + '.open';
    const STORAGE_CONV = scope + '.conversation';
    const STORAGE_CONV_SECTION = scope + '.section';
    const newBtn = widget.querySelector('[data-ai-chat-new]');
    const context = widget.querySelector('[data-ai-chat-context]');
    const initialContext = context?.textContent ?? '';
    let busy = false;
    let historyLoaded = false;
    let selectionRevision = 0;
    let canSend = true;

    // 初期 welcome 要素 (Blade で出力された「ウェルカム文 + サジェスト」) を clone して保存。
    // 「+ 新規」ボタンや過去履歴復元時に同じ DOM を再生成して、初期表示と完全に同じ見た目を維持する。
    const initialWelcome = messagesEl.querySelector('[data-ai-chat-welcome]');
    const welcomeTemplate = initialWelcome ? initialWelcome.cloneNode(true) : null;

    let lastFocus = null;
    let currentConversationId = null;
    try {
        const savedConvId = sessionStorage.getItem(STORAGE_CONV);
        const savedSectionId = sessionStorage.getItem(STORAGE_CONV_SECTION);
        // 同じ section コンテキスト (両方とも全般 = null、または同じ section_id) なら継続使用
        // 異なる section に移動していたら、古い会話を引きずらないようリセット
        if (savedConvId && savedSectionId === (sectionId ?? '')) {
            currentConversationId = savedConvId;
        } else {
            sessionStorage.removeItem(STORAGE_CONV);
            sessionStorage.removeItem(STORAGE_CONV_SECTION);
        }
    } catch (e) {
        currentConversationId = null;
    }

    function setOpen(open) {
        if (open) {
            lastFocus = document.activeElement;
            panel.classList.remove('hidden');
            panel.classList.add('flex');
            panel.setAttribute('aria-modal', 'true');
            panel.setAttribute('aria-hidden', 'false');
            panel.removeAttribute('inert');
            fab.style.display = 'none';
            try { sessionStorage.setItem(STORAGE_OPEN, '1'); } catch (e) {}
            input?.focus();
        } else {
            panel.classList.add('hidden');
            panel.classList.remove('flex');
            panel.removeAttribute('aria-modal');
            panel.setAttribute('aria-hidden', 'true');
            panel.setAttribute('inert', '');
            fab.style.display = '';
            try { sessionStorage.setItem(STORAGE_OPEN, '0'); } catch (e) {}
            if (lastFocus && typeof lastFocus.focus === 'function') {
                lastFocus.focus();
            }
        }
    }

    function removeWelcome() {
        // 過去メッセージを表示する前 or 新規会話ボタン押下時に、ウェルカム文 + サジェストを消す
        const welcome = messagesEl.querySelector('[data-ai-chat-welcome]');
        if (welcome) welcome.remove();
    }

    function appendUserBubble(content) {
        removeWelcome();
        messagesEl.insertAdjacentHTML('beforeend', `
            <div class="flex gap-2 max-w-[86%] ml-auto flex-row-reverse">
                <span class="w-[26px] h-[26px] rounded-full bg-success-700 text-white inline-flex items-center justify-center text-[10px] font-bold flex-shrink-0">${escapeHtml(widget.dataset.viewerInitials)}</span>
                <div>
                    <div class="bg-secondary-600 text-white rounded-[13px] px-3.5 py-2.5 text-[13px] leading-relaxed">
                        ${escapeHtml(content)}
                    </div>
                </div>
            </div>
        `);
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    function appendTypingBubble() {
        const node = document.createElement('div');
        node.className = 'flex gap-2 max-w-[86%]';
        node.dataset.typing = '1';
        node.innerHTML = `
            <span class="w-[26px] h-[26px] rounded-full bg-secondary-600 text-white inline-flex items-center justify-center flex-shrink-0">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" class="w-3 h-3" aria-hidden="true"><path d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z"/></svg>
            </span>
            <div>
                <div class="bg-white border border-subtle rounded-[13px] px-3.5 py-2.5 text-[13px]">
                    <span class="inline-flex gap-1 py-1.5">
                        <span class="w-1.5 h-1.5 rounded-full bg-secondary-400 animate-bounce" style="animation-delay:0ms"></span>
                        <span class="w-1.5 h-1.5 rounded-full bg-secondary-400 animate-bounce" style="animation-delay:160ms"></span>
                        <span class="w-1.5 h-1.5 rounded-full bg-secondary-400 animate-bounce" style="animation-delay:320ms"></span>
                    </span>
                </div>
            </div>
        `;
        messagesEl.appendChild(node);
        messagesEl.scrollTop = messagesEl.scrollHeight;
        return node;
    }

    function appendAssistantBubble(content, { isError = false } = {}) {
        removeWelcome();
        const bubbleCls = isError
            ? 'bg-danger-50 border border-danger-200 text-danger-900'
            : 'bg-white border border-subtle text-ink-900';
        // assistant: Markdown を sanitize して innerHTML、エラー文言は escapeHtml で literal 表示
        const inner = isError
            ? escapeHtml(content)
            : `<div class="prose prose-sm max-w-none">${renderMarkdown(content)}</div>`;
        messagesEl.insertAdjacentHTML('beforeend', `
            <div class="flex gap-2 max-w-[86%]">
                <span class="w-[26px] h-[26px] rounded-full bg-secondary-600 text-white inline-flex items-center justify-center flex-shrink-0">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" class="w-3 h-3" aria-hidden="true"><path d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z"/></svg>
                </span>
                <div><div class="rounded-[13px] px-3.5 py-2.5 text-[13px] leading-relaxed ${bubbleCls}">${inner}</div></div>
            </div>
        `);
        messagesEl.scrollTop = messagesEl.scrollHeight;
    }

    async function loadConversationHistory(convId) {
        const revision = selectionRevision;
        const isCurrent = () => widget.isConnected && revision === selectionRevision && currentConversationId === convId;
        const query = new URLSearchParams({ widget: '1' });
        if (sectionId) query.set('section_id', sectionId);
        const res = await fetch(`${fullscreenBase}/${encodeURIComponent(convId)}?${query}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (!isCurrent()) return false;
        if (res.status === 403 || res.status === 404) {
            startNewConversation();
            return false;
        }
        if (!res.ok) throw new Error(describeSendError(res.status));

        const data = await res.json();
        if (!isCurrent()) return false;
        if (!Array.isArray(data?.messages)) throw new Error('Invalid conversation history');
        if (context) context.textContent = data.context_label;
        canSend = data.can_send;
        historyLoaded = true;
        messagesEl.replaceChildren();
        if (!data.messages.length) renderWelcomeMessage();
        for (const message of data.messages) {
            if (message.role === 'user') {
                appendUserBubble(message.content);
            } else if (message.status === 'pending') {
                appendTypingBubble().dataset.historyPending = '1';
            } else {
                appendAssistantBubble(message.content, { isError: message.status === 'error' });
            }
        }
        if (!canSend) appendAssistantBubble(describeSendError(403), { isError: true });
        return true;
    }

    function setBusy(value) {
        busy = value;
        sendBtn.disabled = value || !canSend;
        input.disabled = value || !canSend;
        if (newBtn) newBtn.disabled = value;
        if (fullscreenBtn) fullscreenBtn.disabled = value;
    }

    /**
     * Widget 内で「新しい相談」を始める。現在の conversation_id をクリア、メッセージ領域を初期状態 (welcome) に戻す。
     * sessionStorage も削除して、次回送信時に新規会話を作る。
     */
    function startNewConversation() {
        selectionRevision++;
        currentConversationId = null;
        historyLoaded = false;
        canSend = true;
        if (context) context.textContent = initialContext;
        setBusy(busy);
        try {
            sessionStorage.removeItem(STORAGE_CONV);
            sessionStorage.removeItem(STORAGE_CONV_SECTION);
        } catch (e) {}
        // 過去メッセージを全削除して welcome を再生成
        messagesEl.innerHTML = '';
        renderWelcomeMessage();
        input.focus();
    }

    /**
     * Widget の messages エリアを初期状態 (ウェルカム文 + サジェスト) に戻す。
     * 初回 Blade レンダリングで保存しておいた welcomeTemplate をクローンして、
     * 「+ 新規」押下時も初回表示と完全に同じ DOM を表示する。
     */
    function renderWelcomeMessage() {
        if (!welcomeTemplate) return;
        const fresh = welcomeTemplate.cloneNode(true);
        messagesEl.appendChild(fresh);
        // clone した DOM 内のサジェストボタンには listener が無いので attach し直す
        attachSuggestionListeners(fresh);
    }

    /**
     * サジェストボタン (data-ai-chat-suggestion) のクリックで textarea に文字列を入れる。
     * 引数 root を起点に DOM 走査するので、welcome の再生成時も新しい button にバインドし直せる。
     */
    function attachSuggestionListeners(root) {
        root.querySelectorAll('[data-ai-chat-suggestion]').forEach((btn) => {
            btn.addEventListener('click', () => {
                input.value = btn.dataset.aiChatSuggestion;
                input.focus();
            });
        });
    }

    function selectConversation(id) {
        currentConversationId = id;
        historyLoaded = false;
        try {
            sessionStorage.setItem(STORAGE_CONV, id);
            sessionStorage.setItem(STORAGE_CONV_SECTION, sectionId ?? '');
        } catch {}
    }

    async function refreshHistory() {
        if (!currentConversationId) return false;
        try {
            return await loadConversationHistory(currentConversationId);
        } catch {
            historyLoaded = false;
            return false;
        }
    }

    async function send(content) {
        if (busy || !canSend) return;
        setBusy(true);
        let typingNode;
        const revision = selectionRevision;
        const isCurrent = () => widget.isConnected && revision === selectionRevision;

        try {
            if (currentConversationId && !historyLoaded) {
                await refreshHistory();
                if (!isCurrent() || !historyLoaded || !canSend) {
                    if (isCurrent() && canSend) appendAssistantBubble('履歴を取得できませんでした。', { isError: true });
                    return;
                }
            }

            const initial = currentConversationId === null;
            const hadPending = messagesEl.querySelector('[data-history-pending]') !== null;
            const url = initial ? storeUrl : `${fullscreenBase}/${encodeURIComponent(currentConversationId)}/messages`;
            const firstConversation = initial ? { source: 'widget', ...(sectionId ? { section_id: sectionId } : {}) } : null;
            typingNode = appendTypingBubble();
            let result;
            try {
                result = await new AiChatClient(url).sendSync(content, firstConversation);
            } catch {
                result = {};
            }
            typingNode.remove();
            if (!isCurrent()) return;

            const { status, data } = result;
            if (data) {
                if (initial) selectConversation(data.conversation.id);
                input.value = '';
                input.style.height = '';
                const restored = (initial || hadPending) && await refreshHistory();
                if (!isCurrent()) return;
                if (!restored) {
                    appendUserBubble(data.user_message.content);
                    appendAssistantBubble(data.assistant_message.content, { isError: data.assistant_message.status === 'error' });
                    if (initial || hadPending) {
                        appendAssistantBubble('過去の履歴を取得できませんでした。', { isError: true });
                    }
                }
                return;
            }

            const rejected = [401, 403, 404, 419, 422, 429].includes(status);
            if (status === 404) {
                startNewConversation();
            } else if (status === 403) {
                historyLoaded = false;
            }
            const restored = !rejected && await refreshHistory();
            if (!widget.isConnected || (status !== 404 && !isCurrent())) return;
            const notice = restored
                ? '履歴を更新しました。送信した質問の状態をご確認ください。'
                : (!rejected && !currentConversationId
                    ? '送信結果を確認できませんでした。専用画面の会話一覧をご確認ください。'
                    : describeSendError(status));
            appendAssistantBubble(notice, { isError: true });
        } finally {
            typingNode?.remove();
            setBusy(false);
            if (!panel.classList.contains('hidden')) input.focus();
        }
    }

    fab.addEventListener('click', () => setOpen(true));
    closeBtn?.addEventListener('click', () => setOpen(false));
    fullscreenBtn?.addEventListener('click', async () => {
        if (busy) return;
        if (currentConversationId) {
            await restoreHistory();
        }
        window.location.href = currentConversationId && historyLoaded
            ? `${fullscreenBase}/${encodeURIComponent(currentConversationId)}`
            : widget.dataset.indexUrl;
    });

    newBtn?.addEventListener('click', startNewConversation);

    async function restoreHistory() {
        setBusy(true);
        try {
            if (!await refreshHistory() && widget.isConnected && currentConversationId) {
                appendAssistantBubble('履歴を取得できませんでした。', { isError: true });
            }
        } finally {
            setBusy(false);
        }
    }

    if (currentConversationId) restoreHistory();

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !panel.classList.contains('hidden')) setOpen(false);
    });

    // 初期表示の Blade レンダリング由来のサジェストボタンに listener を attach
    attachSuggestionListeners(widget);

    // Input autosize
    input.addEventListener('input', () => {
        input.style.height = 'auto';
        input.style.height = Math.min(96, input.scrollHeight) + 'px';
    });

    // Cmd+Enter (mac) / Ctrl+Enter (Win/Linux) で送信、単独 Enter は textarea デフォルト (改行) を維持
    input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) {
            e.preventDefault();
            const content = input.value.trim();
            if (content) send(content);
        }
    });
    sendBtn.addEventListener('click', () => {
        const content = input.value.trim();
        if (content) send(content);
    });

    // Restore open state
    try {
        if (sessionStorage.getItem(STORAGE_OPEN) === '1') setOpen(true);
    } catch (e) {}
}
