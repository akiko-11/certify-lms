import axios from 'axios';

const endpoint = '/api/v1/notifications';
const prefix = 'data-notification-popover-';
const initialized = new WeakSet();

function setVisible(element, visible) {
    element.hidden = !visible;
    element.classList.toggle('hidden', !visible);
}

function redirectTarget(value) {
    if (typeof value !== 'string' || !value.trim()) return null;

    try {
        const url = new URL(value, window.location.origin);
        return url.origin === window.location.origin && ['http:', 'https:'].includes(url.protocol)
            ? url.href
            : null;
    } catch {
        return null;
    }
}

export function initNotificationPopover() {
    const bell = document.querySelector(`[${prefix}trigger]`);
    const panelId = bell?.getAttribute('aria-controls');
    const panel = panelId && document.getElementById(panelId);
    if (!panel?.hasAttribute?.(`${prefix}panel`) || initialized.has(panel)) return;

    const find = (name) => panel.querySelector(`[${prefix}${name}]`);
    const tabs = ['all', 'unread'].map((name) => panel.querySelector(`[${prefix}tab="${name}"]`));
    const badge = bell.querySelector(`[${prefix}badge]`);
    const count = find('unread-count');
    const list = find('list');
    const items = find('items');
    const loading = find('loading');
    const empty = find('empty');
    const errorRegion = find('error');
    const errorMessage = find('error-message');
    const retry = find('retry');
    const template = find('row-template');
    const markAll = find('mark-all');
    if ([...tabs, badge, count, list, items, loading, empty, errorRegion, errorMessage, retry, template, markAll]
        .some((element) => !element)) return;

    initialized.add(panel);
    const client = axios.create({ headers: { Accept: 'application/json' } });
    let open = false;
    let tab = 'all';
    let generation = 0;
    let listRequest = null;
    let writing = false;
    let refreshAfterWrite = false;
    let csrfReady = false;
    let snapshot = null;
    let refreshNeeded = false;
    let message = '';
    let retryAt = 0;
    let retryTimer;

    function renderState() {
        const hasRows = snapshot?.tab === tab;
        const busy = writing || listRequest !== null;
        const blocked = busy || refreshNeeded || Date.now() < retryAt;
        list.setAttribute('aria-busy', String(busy));
        setVisible(items, hasRows);
        setVisible(loading, listRequest !== null || (writing && refreshNeeded));
        setVisible(empty, hasRows && snapshot.rows.length === 0 && !busy && !message);
        errorMessage.textContent = message;
        setVisible(errorRegion, Boolean(message));
        retry.disabled = busy || Date.now() < retryAt;
        markAll.disabled = blocked || !hasRows || snapshot.unreadCount === 0;
        items.querySelectorAll(`[${prefix}row]`).forEach((row) => {
            row.disabled = blocked;
        });
    }

    function applyList(data, requestedTab) {
        const rows = document.createDocumentFragment();
        for (const notification of data.data) {
            const clone = template.content.cloneNode(true);
            const rowPart = (name) => clone.querySelector(`[${prefix}row${name}]`);
            const row = rowPart('');
            row.dataset.notificationId = notification.id;
            if (notification.is_read) {
                delete row.dataset.unread;
            } else {
                row.dataset.unread = 'true';
            }
            setVisible(rowPart('-dot'), !notification.is_read);
            rowPart('-title').textContent = notification.title;
            rowPart('-message').textContent = notification.preview;
            rowPart('-time').textContent = notification.relative_time;
            rows.append(clone);
        }
        items.replaceChildren(rows);

        const unreadCount = data.unread_count;
        snapshot = { tab: requestedTab, rows: data.data, unreadCount };
        count.textContent = String(unreadCount);
        badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
        setVisible(badge, unreadCount > 0);
        bell.setAttribute('aria-label', `通知 (${unreadCount} 件未読)`);
    }

    function invalidateList() {
        generation += 1;
        listRequest?.abort();
        listRequest = null;
    }

    function errorText(error, fallback) {
        const status = error.response?.status;
        if (status === 401) return 'ログインし直してから通知を確認してください。';
        if (status === 403) return 'この通知機能または通知を操作する権限がありません。';
        if (status === 429) {
            const header = error.response.headers?.['retry-after'];
            const seconds = Number(header);
            const deadline = /^\d+$/.test(header ?? '') ? Date.now() + seconds * 1000 : Date.parse(header);
            if (Number.isFinite(deadline) && deadline > retryAt) {
                retryAt = deadline;
                clearTimeout(retryTimer);
                const enableWhenReady = () => {
                    const remaining = retryAt - Date.now();
                    if (remaining > 0) {
                        retryTimer = setTimeout(enableWhenReady, Math.min(remaining, 2147483647));
                    } else {
                        renderState();
                    }
                };
                enableWhenReady();
            }
            return 'リクエストが多すぎます。時間をおいて再取得してください。';
        }
        return fallback;
    }

    async function loadList({ notice = '', failure = '通知を取得できませんでした。一覧を再取得してください。' } = {}) {
        if (!open || writing) return;
        if (Date.now() < retryAt) {
            refreshNeeded = true;
            message = '時間をおいて一覧を再取得してください。';
            renderState();
            return;
        }

        invalidateList();
        const requestGeneration = generation;
        const requestedTab = tab;
        const controller = new AbortController();
        const isCurrent = () => open && generation === requestGeneration && tab === requestedTab;
        listRequest = controller;
        refreshNeeded = true;
        message = notice;
        renderState();

        try {
            const { data } = await client.get(endpoint, {
                params: { tab: requestedTab },
                signal: controller.signal,
            });
            if (!isCurrent()) return;
            if (!Array.isArray(data?.data) || !Number.isSafeInteger(data.unread_count) || data.unread_count < 0) {
                throw new Error('Invalid notification list');
            }
            applyList(data, requestedTab);
            refreshNeeded = false;
        } catch (error) {
            if (!isCurrent() || axios.isCancel(error)) return;
            const detail = errorText(error, failure);
            message = detail === failure ? failure : `${failure} ${detail}`;
        } finally {
            if (isCurrent()) {
                listRequest = null;
                renderState();
            }
        }
    }

    function selectTab(next) {
        tab = next;
        for (const button of tabs) {
            const selected = button.getAttribute(`${prefix}tab`) === tab;
            button.setAttribute('aria-selected', String(selected));
            button.tabIndex = selected ? 0 : -1;
        }
    }

    function setOpen(next) {
        open = next;
        setVisible(panel, open);
        panel.style.display = open ? 'flex' : 'none';
        panel.classList.toggle('opacity-0', !open);
        panel.classList.toggle('-translate-y-1', !open);
        bell.setAttribute('aria-expanded', String(open));

        if (!open) {
            invalidateList();
            return;
        }

        selectTab('all');
        refreshNeeded = true;
        message = '';
        tabs[0].focus();
        renderState();
        if (writing) {
            refreshAfterWrite = true;
        } else {
            void loadList();
        }
    }

    async function markRead(notificationId = null) {
        if (!open || writing || listRequest || refreshNeeded || snapshot?.tab !== tab || Date.now() < retryAt) return;
        if (notificationId === null && snapshot.unreadCount === 0) return;

        writing = true;
        invalidateList();
        message = '';
        renderState();

        let followUp;
        let postStarted = false;
        try {
            if (!csrfReady) {
                await client.get('/sanctum/csrf-cookie');
                csrfReady = true;
            }

            const path = notificationId === null ? 'read-all' : `${encodeURIComponent(notificationId)}/read`;
            postStarted = true;
            const { data } = await client.post(`${endpoint}/${path}`);

            if (notificationId === null) {
                if (data?.ok !== true) throw new Error('Invalid bulk read confirmation');
                followUp = { failure: '既読化は完了しましたが、表示の更新に失敗しました。一覧を再取得してください。' };
            } else {
                const target = redirectTarget(data?.redirect_url);
                if (target) {
                    window.location.assign(target);
                } else {
                    message = '既読化は完了しましたが、関連画面に移動できませんでした。一覧を再取得してください。';
                    refreshNeeded = true;
                }
            }
        } catch (error) {
            const status = error.response?.status;
            if (status === 419) {
                csrfReady = false;
                followUp = {
                    notice: '既読化は受け付けられませんでした。もう一度操作してください。',
                    failure: 'ログイン状態を確認できませんでした。一覧を再取得してください。',
                };
            } else if (postStarted && notificationId !== null && status === 404) {
                followUp = {
                    notice: 'この通知は利用できなくなりました。',
                    failure: 'この通知は利用できなくなりました。一覧の再取得に失敗しました。',
                };
            } else {
                const fallback = postStarted
                    ? '既読化の結果を確認できませんでした。一覧を再取得してください。'
                    : '既読化の準備に失敗しました。もう一度操作してください。';
                message = errorText(error, fallback);
                if (postStarted || status === 401 || status === 403) refreshNeeded = true;
            }
        } finally {
            const refreshOnReopen = refreshAfterWrite;
            refreshAfterWrite = false;
            writing = false;
            renderState();
            if (open && (followUp || refreshOnReopen)) {
                void loadList(followUp ?? { notice: message });
            }
        }
    }

    bell.addEventListener('click', (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        setOpen(!open);
    });

    // ユーザーメニューがクリックの伝播を止める前に、通知の外側かどうかを判定する。
    document.addEventListener('click', (event) => {
        if (open && !bell.contains(event.target) && !panel.contains(event.target)) setOpen(false);
    }, { capture: true });

    function onEscape(event) {
        if (event.key !== 'Escape' || !open || event.defaultPrevented) return;
        event.preventDefault();
        setOpen(false);
        bell.focus();
    }

    bell.addEventListener('keydown', onEscape);
    panel.addEventListener('keydown', onEscape);

    tabs.forEach((button, index) => {
        button.addEventListener('click', () => {
            const next = button.getAttribute(`${prefix}tab`);
            if (writing || next === tab) return;
            selectTab(next);
            void loadList();
        });
        button.addEventListener('keydown', (event) => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? 1 : 1 - index;
            tabs[next].focus();
        });
    });

    items.addEventListener('click', (event) => {
        const row = event.target.closest(`[${prefix}row]`);
        if (!row?.dataset.notificationId) return;
        event.preventDefault();
        void markRead(row.dataset.notificationId);
    });
    markAll.addEventListener('click', () => void markRead());
    retry.addEventListener('click', () => void loadList());
    setOpen(false);
}
