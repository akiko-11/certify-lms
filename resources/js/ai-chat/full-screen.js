import { AiChatClient, describeSendError } from './chat-client.js';
import { renderFullScreenMessage } from './message-renderer.js';

/**
 * フル画面 AI 相談 (resources/views/ai-chat/show.blade.php) の挙動。
 *
 * - フォーム送信で AiChatClient.sendSync() を呼出
 * - 自分の発言と AI 応答を template から複製してリストに追記
 * - エラー時はリストにエラーバブルを表示 (受講生は同じ内容を送り直して再質問できる)
 */

function initForm() {
    const form = document.querySelector('[data-ai-chat-form]');
    if (!form) return;

    const textarea = form.querySelector('[data-ai-chat-textarea]');
    const submit = form.querySelector('[data-ai-chat-submit]');
    const list = document.querySelector('[data-message-list]');
    const scroller = document.querySelector('[data-message-scroller]');
    const titleEl = document.querySelector('[data-conversation-title]');

    if (!list) return;

    const viewerInitials = form.dataset.viewerInitials;
    const emptyNotice = scroller?.querySelector('[data-empty-messages]');

    function scrollToBottom() {
        if (scroller) scroller.scrollTop = scroller.scrollHeight;
    }

    function autoResize() {
        textarea.style.height = 'auto';
        textarea.style.height = Math.min(140, textarea.scrollHeight) + 'px';
    }

    // AI「考え中」インジケータ(・・・)を AI バブルと同じ見た目で生成して末尾に追加する
    function appendTyping() {
        const template = document.querySelector('[data-ai-chat-message-template]');
        if (!template) return null;
        const node = template.content.firstElementChild.cloneNode(true);
        node.dataset.typing = '1';
        const avatar = node.querySelector('[data-avatar]');
        const author = node.querySelector('[data-author]');
        const bubble = node.querySelector('[data-bubble]');
        const contentEl = node.querySelector('[data-message-content]');
        const timeEl = node.querySelector('[data-time]');
        avatar?.classList.add('bg-secondary-600');
        if (avatar) {
            avatar.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" class="w-3.5 h-3.5" aria-hidden="true"><path d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z"/></svg>';
        }
        if (author) author.textContent = 'AI';
        bubble?.classList.add('bg-white', 'text-ink-900', 'rounded-tl-md', 'shadow-sm', 'border', 'border-subtle');
        if (contentEl) {
            contentEl.innerHTML = '<span class="inline-flex gap-1 py-1.5" aria-label="AI が応答を生成中"><span class="w-1.5 h-1.5 rounded-full bg-secondary-400 animate-bounce" style="animation-delay:0ms"></span><span class="w-1.5 h-1.5 rounded-full bg-secondary-400 animate-bounce" style="animation-delay:160ms"></span><span class="w-1.5 h-1.5 rounded-full bg-secondary-400 animate-bounce" style="animation-delay:320ms"></span></span>';
        }
        if (timeEl) timeEl.textContent = '';
        list.appendChild(node);
        return node;
    }

    // 送信〜AI 応答の間に表示する「考え中」インジケータの参照
    let currentTyping = null;
    function clearTyping() {
        if (currentTyping) {
            currentTyping.remove();
            currentTyping = null;
        }
    }

    textarea.addEventListener('input', autoResize);
    // Cmd+Enter (mac) / Ctrl+Enter (Win/Linux) で送信、単独 Enter は textarea のデフォルト挙動 (改行) を維持
    textarea.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) {
            e.preventDefault();
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        }
    });

    const client = new AiChatClient(form.dataset.storeUrl);
    const breadcrumbTitle = document.querySelector('[data-ai-chat-breadcrumb] [aria-current="page"]');

    function updateTitle({ id, title, breadcrumb_title }) {
        if (id !== form.dataset.conversationId || !title) return;
        const historyTitle = document.querySelector(`[data-history-conversation-title="${CSS.escape(id)}"]`);
        if (historyTitle) historyTitle.textContent = title;
        if (titleEl) titleEl.textContent = title;
        if (breadcrumbTitle && typeof breadcrumb_title === 'string') breadcrumbTitle.textContent = breadcrumb_title;
        const parts = document.title.split(' | ');
        document.title = parts.length > 1 ? `${title} | ${parts[parts.length - 1]}` : title;
    }

    async function restoreHistory() {
        const conversationId = form.dataset.conversationId;
        try {
            const response = await fetch(form.dataset.historyUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!response.ok) return null;

            const { messages } = await response.json();
            if (!form.isConnected || form.dataset.conversationId !== conversationId || !Array.isArray(messages)) return null;
            list.replaceChildren();
            if (messages.length > 0) emptyNotice?.remove();
            for (const message of messages) {
                renderFullScreenMessage(list, message, { viewerInitials });
            }
            return messages.length === 0;
        } catch {
            return null;
        }
    }

    async function showSendError({ status }) {
        // These responses reject the question before it is stored. A lost response or a
        // late result (409) can follow a committed send, so read the canonical history once.
        const rejected = [401, 403, 404, 419, 422, 429].includes(status);
        const historyIsEmpty = rejected ? null : await restoreHistory();
        if (emptyNotice?.isConnected && (rejected || historyIsEmpty === true)) {
            emptyNotice.hidden = false;
        }
        if (!form.isConnected) return;
        renderFullScreenMessage(list, {
            id: 'tmp-error-' + Date.now(),
            role: 'assistant',
            content: !rejected && historyIsEmpty !== null
                ? '履歴を更新しました。送信した質問の状態をご確認ください。'
                : describeSendError(status),
            status: 'error',
            created_at: new Date().toISOString(),
        }, { viewerInitials });
    }

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const content = textarea.value.trim();
        if (!content || submit.disabled) return;

        const hadPending = list.querySelector('[data-message-status="pending"]') !== null;
        if (emptyNotice) emptyNotice.hidden = true;
        submit.disabled = true;
        textarea.disabled = true;
        currentTyping = appendTyping();
        scrollToBottom();

        try {
            const { status, data } = await client.sendSync(content);
            clearTyping();
            if (!form.isConnected) return;
            if (!data) {
                await showSendError({ status });
                return;
            }

            emptyNotice?.remove();
            textarea.value = '';
            const restored = hadPending ? await restoreHistory() : null;
            if (!form.isConnected) return;
            if (restored === null) {
                renderFullScreenMessage(list, data.user_message, { viewerInitials });
                renderFullScreenMessage(list, data.assistant_message, { viewerInitials });
                if (hadPending) {
                    renderFullScreenMessage(list, {
                        id: 'tmp-history-' + Date.now(),
                        role: 'assistant',
                        status: 'error',
                        content: '以前の応答を確認できませんでした。ページを再読み込みしてください。',
                    }, { viewerInitials });
                }
            }
            updateTitle(data.conversation);
        } catch {
            clearTyping();
            if (form.isConnected) await showSendError({});
        } finally {
            submit.disabled = false;
            textarea.disabled = false;
            autoResize();
            if (form.isConnected) textarea.focus();
            scrollToBottom();
        }
    });

    scrollToBottom();
}

/**
 * 「新しい相談」モーダル (new-conversation-modal) の送信フィードバック。
 *
 * モーダルは純 HTML form の POST で、サーバーは会話作成 + 最初の質問の AI 同期応答を待ってから
 * リダイレクトする。その待機中モーダルが無反応に見えないよう、送信ボタンをローディング表示にして
 * 二重送信も防ぐ。POST 自体は preventDefault せずそのまま継続させる。
 */
function initNewConversationModal() {
    const form = document.getElementById('new-ai-chat-form');
    if (!form) return;

    form.addEventListener('submit', () => {
        const submitBtn = document.querySelector('button[form="new-ai-chat-form"][type="submit"]');
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = '開始中…';
        }
    });
}

export function initAiChatFullScreen() {
    initForm();
    initNewConversationModal();
}
