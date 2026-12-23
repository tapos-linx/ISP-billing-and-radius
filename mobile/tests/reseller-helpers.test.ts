import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  buildCredentialSession,
  buildTokenSession,
  deriveMobileRole,
  formatBdt,
  isValidHttpUrl,
  validateActivationInput,
  validateCredentialLoginInput,
  validateTokenLoginInput,
  validateTopupInput,
} from '../utils/reseller-helpers';

describe('LoginScreen helpers', () => {
  it('validates HTTP/HTTPS URLs strictly', () => {
    assert.equal(isValidHttpUrl('https://billing.example.com'), true);
    assert.equal(isValidHttpUrl(' http://localhost:8000 '), true);
    assert.equal(isValidHttpUrl('ftp://billing.example.com'), false);
    assert.equal(isValidHttpUrl('https://'), false);
    assert.equal(isValidHttpUrl(''), false);
  });

  it('validates credential login input branches', () => {
    assert.deepEqual(validateCredentialLoginInput('invalid-url', 'a@b.com', 'pw'), {
      ok: false,
      error: 'Enter a valid API base URL starting with http:// or https://.',
    });
    assert.deepEqual(validateCredentialLoginInput('https://a.test', 'not-an-email', 'pw'), {
      ok: false,
      error: 'Enter a valid email address.',
    });
    assert.deepEqual(validateCredentialLoginInput('https://a.test', '   ', 'pw'), {
      ok: false,
      error: 'Enter a valid email address.',
    });
    assert.deepEqual(validateCredentialLoginInput('https://a.test', 'a@b.com', ''), {
      ok: false,
      error: 'Enter your password.',
    });
    assert.deepEqual(validateCredentialLoginInput(' https://a.test/// ', ' a@b.com ', 'secret'), {
      ok: true,
      cleanOrigin: 'https://a.test',
      cleanEmail: 'a@b.com',
    });
  });

  it('derives role and builds credential sessions accurately', () => {
    assert.equal(deriveMobileRole('ResellerAgent'), 'reseller');
    assert.equal(deriveMobileRole('TenantAdmin'), 'subscriber');
    assert.equal(deriveMobileRole(null), 'subscriber');

    const resellerSession = buildCredentialSession(
      { id: 12, name: 'Rafiq', email: 'rafiq@isp.test', role: 'ResellerAgent', tenant_id: 2 },
      'tok-r',
      'https://a.test'
    );
    assert.deepEqual(resellerSession, {
      role: 'reseller',
      apiOrigin: 'https://a.test',
      token: 'tok-r',
      resellerId: 12,
      tenantId: 2,
      userName: 'Rafiq',
      userEmail: 'rafiq@isp.test',
    });

    const subSession = buildCredentialSession(
      { id: 99, name: 'Sub', email: 'sub@isp.test', role: 'Subscriber', tenant_id: null },
      'tok-s',
      'https://a.test'
    );
    assert.equal(subSession.role, 'subscriber');
    assert.equal(subSession.resellerId, undefined);
    assert.equal(subSession.tenantId, undefined);
  });

  it('validates token login input branches and builds token session', () => {
    assert.deepEqual(
      validateTokenLoginInput({
        apiOrigin: 'bad',
        role: 'subscriber',
        token: '12345678',
        resellerIdInput: '',
        tenantIdInput: '',
      }),
      { ok: false, error: 'Enter a valid API base URL starting with http:// or https://.' }
    );
    assert.deepEqual(
      validateTokenLoginInput({
        apiOrigin: 'https://a.test',
        role: 'subscriber',
        token: 'short',
        resellerIdInput: '',
        tenantIdInput: '',
      }),
      { ok: false, error: 'Enter a valid Bearer API token (minimum 8 characters).' }
    );
    assert.deepEqual(
      validateTokenLoginInput({
        apiOrigin: 'https://a.test/',
        role: 'subscriber',
        token: ' valid-token-9 ',
        resellerIdInput: 'ignored',
        tenantIdInput: 'ignored',
      }),
      {
        ok: true,
        cleanOrigin: 'https://a.test',
        cleanToken: 'valid-token-9',
        resellerId: undefined,
        tenantId: undefined,
      }
    );

    assert.deepEqual(
      validateTokenLoginInput({
        apiOrigin: 'https://a.test',
        role: 'reseller',
        token: 'valid-token-9',
        resellerIdInput: '0',
        tenantIdInput: '',
      }),
      { ok: false, error: 'Reseller ID must be a positive whole number.' }
    );
    assert.deepEqual(
      validateTokenLoginInput({
        apiOrigin: 'https://a.test',
        role: 'reseller',
        token: 'valid-token-9',
        resellerIdInput: '2.5',
        tenantIdInput: '',
      }),
      { ok: false, error: 'Reseller ID must be a positive whole number.' }
    );
    assert.deepEqual(
      validateTokenLoginInput({
        apiOrigin: 'https://a.test',
        role: 'reseller',
        token: 'valid-token-9',
        resellerIdInput: '5',
        tenantIdInput: '-1',
      }),
      { ok: false, error: 'Tenant ID must be a positive whole number when provided.' }
    );
    assert.deepEqual(
      validateTokenLoginInput({
        apiOrigin: 'https://a.test',
        role: 'reseller',
        token: 'valid-token-9',
        resellerIdInput: '5',
        tenantIdInput: '1.2',
      }),
      { ok: false, error: 'Tenant ID must be a positive whole number when provided.' }
    );

    const okReseller = validateTokenLoginInput({
      apiOrigin: 'https://a.test/',
      role: 'reseller',
      token: 'valid-token-9',
      resellerIdInput: ' 5 ',
      tenantIdInput: ' 2 ',
    });
    assert.deepEqual(okReseller, {
      ok: true,
      cleanOrigin: 'https://a.test',
      cleanToken: 'valid-token-9',
      resellerId: 5,
      tenantId: 2,
    });

    assert.deepEqual(
      validateTokenLoginInput({
        apiOrigin: 'https://a.test',
        role: 'reseller',
        token: 'valid-token-9',
        resellerIdInput: '5',
        tenantIdInput: '   ',
      }),
      {
        ok: true,
        cleanOrigin: 'https://a.test',
        cleanToken: 'valid-token-9',
        resellerId: 5,
        tenantId: undefined,
      }
    );

    assert.deepEqual(
      buildTokenSession({
        role: 'reseller',
        apiOrigin: 'https://a.test',
        token: 'valid-token-9',
        resellerId: 5,
        tenantId: 2,
      }),
      {
        role: 'reseller',
        apiOrigin: 'https://a.test',
        token: 'valid-token-9',
        resellerId: 5,
        tenantId: 2,
      }
    );
  });
});

describe('ResellerDashboardScreen helpers', () => {
  it('formats BDT currency values with 2 decimals and separators', () => {
    assert.equal(formatBdt(0), 'BDT 0.00');
    assert.equal(formatBdt(1250), 'BDT 1,250.00');
    assert.equal(formatBdt(1234567.8), 'BDT 1,234,567.80');
    assert.equal(formatBdt(99.999), 'BDT 100.00');
  });

  it('validates subscriber activation input branches', () => {
    assert.deepEqual(validateActivationInput(false, 'sub-1', '500'), {
      ok: false,
      error: 'Wallet is not loaded yet.',
    });
    assert.deepEqual(validateActivationInput(true, '   ', '500'), {
      ok: false,
      error: 'Subscriber ID is required.',
    });
    assert.deepEqual(validateActivationInput(true, 'sub-1', '0.99'), {
      ok: false,
      error: 'Plan amount must be at least BDT 1.00.',
    });
    assert.deepEqual(validateActivationInput(true, 'sub-1', 'abc'), {
      ok: false,
      error: 'Plan amount must be at least BDT 1.00.',
    });
    assert.deepEqual(validateActivationInput(true, ' sub-1 ', ' 750.5 '), {
      ok: true,
      subscriberId: 'sub-1',
      amountBdt: 750.5,
    });
  });

  it('validates wallet top-up input branches', () => {
    assert.deepEqual(validateTopupInput(false, '500', 'REF123', ''), {
      ok: false,
      error: 'Wallet is not loaded yet.',
    });
    assert.deepEqual(validateTopupInput(true, '0', 'REF123', ''), {
      ok: false,
      error: 'Top-up amount must be at least BDT 1.00.',
    });
    assert.deepEqual(validateTopupInput(true, 'NaN', 'REF123', ''), {
      ok: false,
      error: 'Top-up amount must be at least BDT 1.00.',
    });
    assert.deepEqual(validateTopupInput(true, '500', 'AB', ''), {
      ok: false,
      error: 'Reference ID is required (minimum 3 characters).',
    });
    assert.deepEqual(validateTopupInput(true, ' 1000 ', ' BK-901 ', '   '), {
      ok: true,
      amountBdt: 1000,
      referenceId: 'BK-901',
      description: undefined,
    });
    assert.deepEqual(validateTopupInput(true, '1000', 'BK-901', ' Bank deposit '), {
      ok: true,
      amountBdt: 1000,
      referenceId: 'BK-901',
      description: 'Bank deposit',
    });
  });
});
