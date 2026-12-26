import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createNotificationClient, errorMessage, formatUnreadCount, sameOriginUrl } from '../../resources/js/notifications/client.js';

const origin = 'http://localhost:8000';

function fixture(responses, cookie = 'other=1; XSRF-TOKEN=encrypted%3D%3D') {
    const calls = [];
    const client = createNotificationClient({
        origin, listUrl: '/api/v1/notifications',
        readAllUrl: '/api/v1/notifications/read-all',
        csrfUrl: '/sanctum/csrf-cookie',
        cookie: () => cookie,
        fetcher: async (url, options) => {
            calls.push({ url, options });
            const response = responses.shift();
            if (response instanceof Error) throw response;
            return { ok: response.status >= 200 && response.status < 300, status: response.status, json: async () => response.body };
        },
    });
    return { calls, client };
}

test('list uses same-origin session and passes selected tab', async () => {
    const body = { data: [], unread_count: 101 };
    const { client, calls } = fixture([{ status: 200, body }]);
    assert.deepEqual(await client.list('unread'), body);
    assert.equal(calls[0].url, origin + '/api/v1/notifications?tab=unread');
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.equal(calls[0].options.headers.Accept, 'application/json');
    assert.equal(formatUnreadCount(0), '0');
    assert.equal(formatUnreadCount(99), '99');
    assert.equal(formatUnreadCount(100), '99+');
});

test('mark all obtains CSRF cookie before POST and uses server snapshot', async () => {
    const body = { data: [], unread_count: 0 };
    const { client, calls } = fixture([{ status: 204 }, { status: 200, body }]);
    assert.deepEqual(await client.markAll('unread'), body);
    assert.equal(calls[0].url, origin + '/sanctum/csrf-cookie');
    assert.equal(calls[1].url, origin + '/api/v1/notifications/read-all?tab=unread');
    assert.equal(calls[1].options.method, 'POST');
    assert.equal(calls[1].options.headers['X-XSRF-TOKEN'], 'encrypted==');
    assert.equal(calls[1].options.credentials, 'same-origin');
});

test('mark read returns server-authorized redirect and unread count', async () => {
    const body = { redirect_url: '/meetings?filter=all', unread_count: 1 };
    const { client } = fixture([{ status: 204 }, { status: 200, body }]);
    assert.deepEqual(await client.markRead('/api/v1/notifications/id/read'), body);
});

test('403, 419 and connection failure reject without a success snapshot', async () => {
    for (const status of [403, 419]) {
        const { client } = fixture([{ status: 204 }, { status, body: {} }]);
        await assert.rejects(client.markAll('all'), error => {
            assert.equal(error.status, status);
            assert.ok(errorMessage(error).length > 0);
            return true;
        });
    }
    const { client } = fixture([new Error('offline')]);
    await assert.rejects(client.list('all'), /offline/);
});

test('missing or failed CSRF cookie prevents the mutation request', async () => {
    const noCookie = fixture([{ status: 204 }], '');
    await assert.rejects(noCookie.client.markAll('all'), /CSRF cookie/);
    assert.equal(noCookie.calls.length, 1);
    const failed = fixture([{ status: 401 }]);
    await assert.rejects(failed.client.markAll('all'));
    assert.equal(failed.calls.length, 1);
});

test('cross-origin read or redirect URLs and invalid response shape are rejected', async () => {
    assert.throws(() => sameOriginUrl('https://other.example/', origin), /Invalid/);
    const external = fixture([{ status: 204 }]);
    await assert.rejects(external.client.markRead('https://other.example/read'), /Invalid/);
    assert.equal(external.calls.length, 1);
    const redirect = fixture([{ status: 204 }, { status: 200, body: { redirect_url: 'https://other.example/', unread_count: 0 } }]);
    await assert.rejects(redirect.client.markRead('/api/v1/notifications/id/read'), /Invalid/);
    const invalid = fixture([{ status: 200, body: { data: [], unread_count: '0' } }]);
    await assert.rejects(invalid.client.list('all'), /Invalid/);
});
