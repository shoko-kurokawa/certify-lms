import { createNotificationClient, errorMessage, formatUnreadCount } from './client.js';

export function initNotificationPopover() {
    const root = document.querySelector('[data-notification-popover]');
    if (!root) return;

    const find = name => root.querySelector('[data-notification-popover-' + name + ']');
    const trigger = find('trigger');
    const panel = find('panel');
    const list = find('items');
    const template = find('row-template');
    const error = find('error');
    const empty = find('empty');
    const loading = find('loading');
    const badge = find('badge');
    const unreadCount = find('unread-count');
    const markAll = find('mark-all');
    const tabs = [...root.querySelectorAll('[data-notification-popover-tab]')];
    if (![trigger, panel, list, template, error, empty, loading, badge, unreadCount, markAll].every(Boolean)) return;

    const client = createNotificationClient({
        origin: window.location.origin,
        listUrl: root.dataset.notificationListUrl,
        readAllUrl: root.dataset.notificationReadAllUrl,
        csrfUrl: root.dataset.notificationCsrfUrl,
    });
    let open = false;
    let busy = false;
    let activeTab = 'all';
    const initialCount = Number(root.dataset.notificationInitialUnreadCount);
    let count = Number.isSafeInteger(initialCount) && initialCount >= 0 ? initialCount : null;

    function setCount(nextCount) {
        count = nextCount;
        const label = formatUnreadCount(count);
        badge.textContent = label;
        badge.classList.toggle('hidden', count === 0);
        unreadCount.textContent = label;
        trigger.setAttribute('aria-label', '通知 (' + count + ' 件未読)');
    }

    function setBusy(value) {
        busy = value;
        panel.setAttribute('aria-busy', String(value));
        loading.classList.toggle('hidden', !value);
        for (const tab of tabs) tab.disabled = value;
        markAll.disabled = value || count === null || count === 0;
    }

    function render(payload, tab) {
        const fragment = document.createDocumentFragment();
        for (const row of payload.data) {
            const clone = template.content.cloneNode(true);
            const link = clone.querySelector('[data-notification-popover-row]');
            const unread = row.read_at === null;
            link.dataset.unread = String(unread);
            link.dataset.readUrl = row.read_url;
            const dot = clone.querySelector('[data-notification-popover-row-dot]');
            dot.classList.toggle('invisible', !unread);
            if (unread) dot.setAttribute('aria-label', '未読');
            // HTML として解釈させない。お知らせなどのユーザー入力は文字列で描画する。
            clone.querySelector('[data-notification-popover-row-title]').textContent = row.title ?? '通知';
            clone.querySelector('[data-notification-popover-row-message]').textContent = row.message ?? '';
            clone.querySelector('[data-notification-popover-row-time]').textContent = row.relative_time ?? '';
            fragment.append(clone);
        }
        list.replaceChildren(fragment);
        activeTab = tab;
        empty.textContent = tab === 'unread' ? '未読の通知はありません。' : '通知はありません。';
        empty.classList.toggle('hidden', payload.data.length !== 0);
        for (const button of tabs) {
            button.setAttribute('aria-selected', String(button.dataset.notificationPopoverTab === tab));
        }
        setCount(payload.unread_count);
    }

    async function run(action) {
        if (busy) return;
        setBusy(true);
        error.classList.add('hidden');
        try {
            await action();
        } catch (failure) {
            // 既読化失敗時は一覧・バッジ・タブ件数を変更しない。
            error.textContent = errorMessage(failure);
            error.classList.remove('hidden');
        } finally {
            setBusy(false);
        }
    }

    function load(tab) {
        return run(async () => render(await client.list(tab), tab));
    }

    function fitPanel() {
        panel.style.right = '';
        const left = panel.getBoundingClientRect().left;
        if (left < 8) panel.style.right = -(8 - left) + 'px';
    }

    function show() {
        open = true;
        trigger.setAttribute('aria-expanded', 'true');
        panel.style.display = 'flex';
        panel.classList.remove('hidden', 'opacity-0', '-translate-y-1');
        fitPanel();
        void load(activeTab);
    }

    function close(returnFocus = false) {
        open = false;
        trigger.setAttribute('aria-expanded', 'false');
        panel.style.display = 'none';
        panel.classList.add('hidden', 'opacity-0', '-translate-y-1');
        if (returnFocus) trigger.focus();
    }

    trigger.addEventListener('click', event => {
        event.preventDefault();
        if (open) close();
        else show();
    });
    for (const tab of tabs) {
        tab.addEventListener('click', () => void load(tab.dataset.notificationPopoverTab));
    }
    markAll.addEventListener('click', () => {
        void run(async () => render(await client.markAll(activeTab), activeTab));
    });
    list.addEventListener('click', event => {
        const row = event.target.closest('[data-notification-popover-row]');
        if (!row) return;
        event.preventDefault();
        void run(async () => {
            const payload = await client.markRead(row.dataset.readUrl);
            setCount(payload.unread_count);
            row.dataset.unread = 'false';
            row.querySelector('[data-notification-popover-row-dot]').classList.add('invisible');
            window.location.assign(payload.redirect_url);
        });
    });
    document.addEventListener('click', event => {
        if (open && !root.contains(event.target)) close();
    });
    document.addEventListener('keydown', event => {
        if (open && event.key === 'Escape') {
            event.preventDefault();
            close(true);
        }
    });
    window.addEventListener('resize', () => { if (open) fitPanel(); });
    setBusy(false);
}
