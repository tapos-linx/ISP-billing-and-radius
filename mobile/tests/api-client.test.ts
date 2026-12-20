import assert from 'node:assert/strict';
import { afterEach, describe, it } from 'node:test';
import { SelfCareApiClient } from '../services/api';

type FetchCall = { url: string; init?: RequestInit };

const originalFetch = globalThis.fetch;
const originalEnvUrl = process.env.EXPO_PUBLIC_API_URL;

function mockFetchJson(body: unknown, status = 200): FetchCall[] {
  const calls: FetchCall[] = [];
  globalThis.fetch = (async (input: string | URL | Request, init?: RequestInit) => {
    calls.push({ url: String(input), init });
    return {
      ok: status >= 200 && status < 300,
      status,
      json: async () => body,
    } as Response;
  }) as typeof fetch;
  return calls;
}

afterEach(() => {
  globalThis.fetch = originalFetch;
  if (originalEnvUrl === undefined) {
    delete process.env.EXPO_PUBLIC_API_URL;
  } else {
    process.env.EXPO_PUBLIC_API_URL = originalEnvUrl;
  }
});

describe('SelfCareApiClient origin & headers', () => {
  it('normalizes explicit origin and strips trailing path suffixes', () => {
    assert.equal(
      new SelfCareApiClient('https://bss.example.com///').getApiOrigin(),
      'https://bss.example.com'
    );
    assert.equal(
      new SelfCareApiClient('https://bss.example.com/api/v1/').getApiOrigin(),
      'https://bss.example.com'
    );
    assert.equal(
      new SelfCareApiClient('https://bss.example.com/api/v1/reseller').getApiOrigin(),
      'https://bss.example.com'
    );
    assert.equal(
      new SelfCareApiClient('https://bss.example.com/api/v1/mobile/selfcare/').getApiOrigin(),
      'https://bss.example.com'
    );
  });

  it('resolves origin from EXPO_PUBLIC_API_URL and defaults to localhost:8000', () => {
    process.env.EXPO_PUBLIC_API_URL = '  https://env.example.isp/api/v1/  ';
    assert.equal(new SelfCareApiClient().getApiOrigin(), 'https://env.example.isp');

    process.env.EXPO_PUBLIC_API_URL = '   ';
    assert.equal(new SelfCareApiClient().getApiOrigin(), 'http://localhost:8000');

    delete process.env.EXPO_PUBLIC_API_URL;
    assert.equal(new SelfCareApiClient().getApiOrigin(), 'http://localhost:8000');
  });

  it('updates base URL and trims/clears Bearer auth token', () => {
    const client = new SelfCareApiClient('http://a.test');
    client.setBaseUrl('https://b.test/api/v1');
    assert.equal(client.getBaseUrl(), 'https://b.test/api/v1/mobile/selfcare');
    assert.equal(client.getResellerBaseUrl(), 'https://b.test/api/v1/reseller');
    assert.equal(client.getAuthBaseUrl(), 'https://b.test/api/v1/auth');

    client.setAuthToken('  tok_12345678  ');
    assert.equal(client.getAuthToken(), 'tok_12345678');

    client.setAuthToken('   ');
    assert.equal(client.getAuthToken(), null);
  });

  it('builds auth headers with optional Bearer token and extra headers', () => {
    const client = new SelfCareApiClient('https://bss.example.com');
    const unauthHeaders = client.buildAuthHeaders();
    assert.equal(unauthHeaders['Content-Type'], 'application/json');
    assert.equal(unauthHeaders.Accept, 'application/json');
    assert.equal(unauthHeaders.Authorization, undefined);

    client.setAuthToken('secret-token-abc');
    const authedHeaders = client.buildAuthHeaders({ 'X-Request-Id': 'req-1' });
    assert.equal(authedHeaders.Authorization, 'Bearer secret-token-abc');
    assert.equal(authedHeaders['X-Request-Id'], 'req-1');
  });
});

describe('SelfCareApiClient auth endpoints', () => {
  it('login stores Bearer token and posts JSON credentials', async () => {
    const calls = mockFetchJson({
      token: 'issued-bearer-token',
      token_type: 'Bearer',
      user: { id: 7, name: 'Reseller One', email: 'r@isp.test', role: 'ResellerAgent', tenant_id: 1 },
    });

    const client = new SelfCareApiClient('https://bss.example.com');
    const res = await client.login({
      email: 'r@isp.test',
      password: 'pw',
      device_name: 'carrier-mobile-android',
    });

    assert.equal(res.token, 'issued-bearer-token');
    assert.equal(client.getAuthToken(), 'issued-bearer-token');
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, 'https://bss.example.com/api/v1/auth/login');
    assert.equal(calls[0].init?.method, 'POST');
    assert.equal(
      calls[0].init?.body,
      JSON.stringify({ email: 'r@isp.test', password: 'pw', device_name: 'carrier-mobile-android' })
    );
  });

  it('me and logout call expected endpoints with Bearer token', async () => {
    const client = new SelfCareApiClient('https://bss.example.com', 'tok-xyz');

    const meCalls = mockFetchJson({
      user: { id: 7, name: 'Reseller One', email: 'r@isp.test', role: 'ResellerAgent', tenant_id: 1 },
    });
    const meRes = await client.me();
    assert.equal(meRes.user.email, 'r@isp.test');
    assert.equal(meCalls[0].url, 'https://bss.example.com/api/v1/auth/me');
    assert.equal((meCalls[0].init?.headers as Record<string, string>).Authorization, 'Bearer tok-xyz');

    const logoutCalls = mockFetchJson({ status: 'success', message: 'Token revoked' });
    const logoutRes = await client.logout();
    assert.equal(logoutRes.status, 'success');
    assert.equal(logoutCalls[0].url, 'https://bss.example.com/api/v1/auth/logout');
    assert.equal(logoutCalls[0].init?.method, 'POST');
    assert.equal(
      (logoutCalls[0].init?.headers as Record<string, string>).Authorization,
      'Bearer tok-xyz'
    );
  });
});

describe('SelfCareApiClient reseller endpoints', () => {
  it('getResellerWallet appends tenant_id only for positive integers', async () => {
    const client = new SelfCareApiClient('https://bss.example.com', 'tok-reseller');
    const calls = mockFetchJson({ status: 'success', data: { wallet_id: 'w-1' } });

    await client.getResellerWallet(42, 3);
    await client.getResellerWallet(42, 0);
    await client.getResellerWallet(42, -5);
    await client.getResellerWallet(42, 1.5);
    await client.getResellerWallet(42);

    assert.equal(calls[0].url, 'https://bss.example.com/api/v1/reseller/wallets/42?tenant_id=3');
    assert.equal(calls[1].url, 'https://bss.example.com/api/v1/reseller/wallets/42');
    assert.equal(calls[2].url, 'https://bss.example.com/api/v1/reseller/wallets/42');
    assert.equal(calls[3].url, 'https://bss.example.com/api/v1/reseller/wallets/42');
    assert.equal(calls[4].url, 'https://bss.example.com/api/v1/reseller/wallets/42');
  });

  it('getResellerTransactions encodes walletId and calls GET', async () => {
    const client = new SelfCareApiClient('https://bss.example.com', 'tok-reseller');
    const calls = mockFetchJson({ status: 'success', data: [] });

    await client.getResellerTransactions('wallet/abc 1');
    assert.equal(
      calls[0].url,
      'https://bss.example.com/api/v1/reseller/wallets/wallet%2Fabc%201/transactions'
    );
  });

  it('topupResellerWallet and debitResellerActivation POST JSON payloads', async () => {
    const client = new SelfCareApiClient('https://bss.example.com', 'tok-reseller');

    const topupCalls = mockFetchJson({ status: 'success', data: { balance_after_bdt: 1500 } });
    await client.topupResellerWallet('w-1', {
      amount_bdt: 500,
      reference_id: 'BKASH-9001',
      description: 'Cash deposit',
    });
    assert.equal(topupCalls[0].url, 'https://bss.example.com/api/v1/reseller/wallets/w-1/topup');
    assert.equal(topupCalls[0].init?.method, 'POST');
    assert.equal(
      topupCalls[0].init?.body,
      JSON.stringify({ amount_bdt: 500, reference_id: 'BKASH-9001', description: 'Cash deposit' })
    );

    const actCalls = mockFetchJson({ status: 'success', data: { balance_after_bdt: 1000 } });
    await client.debitResellerActivation('w-1', {
      subscriber_id: 'sub-99',
      plan_amount_bdt: 500,
    });
    assert.equal(actCalls[0].url, 'https://bss.example.com/api/v1/reseller/wallets/w-1/activate');
    assert.equal(actCalls[0].init?.method, 'POST');
    assert.equal(
      actCalls[0].init?.body,
      JSON.stringify({ subscriber_id: 'sub-99', plan_amount_bdt: 500 })
    );
  });
});

describe('SelfCareApiClient error handling', () => {
  it('prefers message, falls back to error, HTTP status, and JSON parse failure message', async () => {
    const client = new SelfCareApiClient('https://bss.example.com');

    mockFetchJson({ message: 'Invalid credentials.' }, 401);
    await assert.rejects(() => client.me(), { message: 'Invalid credentials.' });

    mockFetchJson({ error: 'Insufficient balance' }, 422);
    await assert.rejects(() => client.me(), { message: 'Insufficient balance' });

    mockFetchJson({}, 503);
    await assert.rejects(() => client.me(), { message: 'HTTP error 503' });

    globalThis.fetch = (async () =>
      ({
        ok: false,
        status: 500,
        json: async () => {
          throw new SyntaxError('Unexpected token');
        },
      }) as unknown as Response) as typeof fetch;
    await assert.rejects(() => client.me(), { message: 'Network request failed' });
  });
});
