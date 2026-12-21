/**
 * AI 相談用の最小 HTTP クライアント。
 *
 * sendSync: POST /ai-chat/conversations/{id}/messages → JSON {user_message, assistant_message, conversation}
 *
 * フル画面 / ウィジェット 双方から呼び出される。CSRF トークンは <meta name="csrf-token"> から取得。
 */

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

export class AiChatClient {
    constructor(storeUrl) {
        this.storeUrl = storeUrl;
    }

    async sendSync(content, firstConversation = null) {
        const body = firstConversation === null
            ? { content }
            : { ...firstConversation, message: content };

        const response = await fetch(this.storeUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        });

        const data = await response.json().catch(() => null);
        const hasMessages = data?.user_message && data?.assistant_message && data?.conversation?.id;
        return {
            status: response.status,
            data: (response.ok || response.status === 502) && hasMessages ? data : null,
        };
    }

}

export function describeSendError(status) {
    switch (status) {
        case 403: return 'この会話には質問を送信できません。';
        case 404: return '会話が見つからないか、AI相談を利用できません。';
        case 409: return 'AI が応答中か、応答の受付期限が終了しました。履歴をご確認ください。';
        case 422: return '入力内容を確認してください (1-2000 文字)。';
        case 429: return '本日の利用上限に達しました。明日 0:00 以降に再度ご利用ください。';
        case 500: return 'AI相談を現在利用できません。';
        default: return '送信結果を確認できませんでした。履歴をご確認ください。';
    }
}
