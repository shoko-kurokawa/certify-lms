// Cookie セッション認証専用。API トークンは発行・保存しない。
export function formatUnreadCount(count) {
    return count > 99 ? '99+' : String(count);
}

export function sameOriginUrl(url, origin) {
    const parsed = new URL(url, origin);
    if (parsed.origin !== origin || !['http:', 'https:'].includes(parsed.protocol)) {
        throw new Error('Invalid notification URL');
    }
    return parsed;
}

function xsrfToken(cookie) {
    const value = cookie.split(';').map(part => part.trim())
        .find(part => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
    if (!value) throw new Error('CSRF cookie not found');
    return decodeURIComponent(value);
}

export function createNotificationClient({
    origin, listUrl, readAllUrl, csrfUrl,
    fetcher = (...args) => fetch(...args),
    cookie = () => document.cookie,
}) {
    async function request(url, method = 'GET', headers = {}) {
        const response = await fetcher(sameOriginUrl(url, origin).href, {
            method,
            credentials: 'same-origin',
            referrerPolicy: 'same-origin',
            redirect: 'error',
            cache: 'no-store',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...headers },
        });
        if (!response.ok) {
            const error = new Error('HTTP ' + response.status);
            error.status = response.status;
            throw error;
        }
        return response;
    }

    function withTab(url, tab) {
        const parsed = sameOriginUrl(url, origin);
        parsed.searchParams.set('tab', tab);
        return parsed.href;
    }

    async function post(url) {
        // CSRF cookie の初期化と、復号前の URL デコード済み X-XSRF-TOKEN を送信。
        // 初期化失敗時は POST しない。セッション切れを成功扱いしない。
        await request(csrfUrl);
        const response = await request(url, 'POST', { 'X-XSRF-TOKEN': xsrfToken(cookie()) });
        return response.json();
    }

    function validateCount(payload) {
        if (!Number.isSafeInteger(payload?.unread_count) || payload.unread_count < 0) {
            throw new Error('Invalid unread count');
        }
        return payload;
    }

    function validateSnapshot(payload) {
        validateCount(payload);
        if (!Array.isArray(payload.data)) throw new Error('Invalid notification list');
        for (const row of payload.data) {
            if (typeof row?.id !== 'string' || typeof row.read_url !== 'string') {
                throw new Error('Invalid notification row');
            }
            sameOriginUrl(row.read_url, origin);
        }
        return payload;
    }

    return {
        async list(tab) {
            const response = await request(withTab(listUrl, tab));
            return validateSnapshot(await response.json());
        },
        async markAll(tab) {
            return validateSnapshot(await post(withTab(readAllUrl, tab)));
        },
        async markRead(readUrl) {
            const payload = validateCount(await post(readUrl));
            if (typeof payload.redirect_url !== 'string') throw new Error('Invalid redirect');
            sameOriginUrl(payload.redirect_url, origin);
            return payload;
        },
    };
}

export function errorMessage(error) {
    if (error?.status === 401 || error?.status === 419) {
        return 'セッションの有効期限が切れた可能性があります。画面を再読み込みして再度お試しください。';
    }
    if (error?.status === 403 || error?.status === 404) {
        return '通知にアクセスできませんでした。もう一度お試しください。';
    }
    if (error?.status === 429) {
        return 'リクエストが多すぎます。少し時間をおいて再度お試しください。';
    }
    return '通知を取得・更新できませんでした。通信状況を確認して再度お試しください。';
}
