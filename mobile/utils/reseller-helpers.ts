import type { AuthUser, MobileUserRole } from '../types/reseller-api';

export interface MobileSession {
  role: MobileUserRole;
  apiOrigin: string;
  token: string;
  resellerId?: number;
  tenantId?: number;
  userName?: string;
  userEmail?: string;
}

export type ValidationFailure = { ok: false; error: string };

export function isValidHttpUrl(value: string): boolean {
  return /^https?:\/\/[^/\s]+/i.test(value.trim());
}

export function cleanApiOriginInput(apiOrigin: string): string {
  return apiOrigin.trim().replace(/\/+$/, '');
}

export function validateCredentialLoginInput(
  apiOrigin: string,
  email: string,
  password: string
): { ok: true; cleanOrigin: string; cleanEmail: string } | ValidationFailure {
  const cleanOrigin = cleanApiOriginInput(apiOrigin);
  if (!isValidHttpUrl(cleanOrigin)) {
    return {
      ok: false,
      error: 'Enter a valid API base URL starting with http:// or https://.',
    };
  }

  const cleanEmail = email.trim();
  if (!cleanEmail || !cleanEmail.includes('@')) {
    return { ok: false, error: 'Enter a valid email address.' };
  }

  if (password.length === 0) {
    return { ok: false, error: 'Enter your password.' };
  }

  return { ok: true, cleanOrigin, cleanEmail };
}

export function deriveMobileRole(backendRole: string | null): MobileUserRole {
  return backendRole === 'ResellerAgent' ? 'reseller' : 'subscriber';
}

export function buildCredentialSession(
  user: AuthUser,
  token: string,
  apiOrigin: string
): MobileSession {
  const derivedRole = deriveMobileRole(user.role);

  return {
    role: derivedRole,
    apiOrigin,
    token,
    resellerId: derivedRole === 'reseller' ? user.id : undefined,
    tenantId: user.tenant_id ?? undefined,
    userName: user.name,
    userEmail: user.email,
  };
}

export function validateTokenLoginInput(input: {
  apiOrigin: string;
  role: MobileUserRole;
  token: string;
  resellerIdInput: string;
  tenantIdInput: string;
}):
  | {
      ok: true;
      cleanOrigin: string;
      cleanToken: string;
      resellerId?: number;
      tenantId?: number;
    }
  | ValidationFailure {
  const cleanOrigin = cleanApiOriginInput(input.apiOrigin);
  if (!isValidHttpUrl(cleanOrigin)) {
    return {
      ok: false,
      error: 'Enter a valid API base URL starting with http:// or https://.',
    };
  }

  const cleanToken = input.token.trim();
  if (cleanToken.length < 8) {
    return {
      ok: false,
      error: 'Enter a valid Bearer API token (minimum 8 characters).',
    };
  }

  let resellerId: number | undefined;
  let tenantId: number | undefined;

  if (input.role === 'reseller') {
    const parsedReseller = Number(input.resellerIdInput.trim());
    if (!Number.isInteger(parsedReseller) || parsedReseller <= 0) {
      return {
        ok: false,
        error: 'Reseller ID must be a positive whole number.',
      };
    }
    resellerId = parsedReseller;

    const cleanTenant = input.tenantIdInput.trim();
    if (cleanTenant.length > 0) {
      const parsedTenant = Number(cleanTenant);
      if (!Number.isInteger(parsedTenant) || parsedTenant <= 0) {
        return {
          ok: false,
          error: 'Tenant ID must be a positive whole number when provided.',
        };
      }
      tenantId = parsedTenant;
    }
  }

  return { ok: true, cleanOrigin, cleanToken, resellerId, tenantId };
}

export function buildTokenSession(input: {
  role: MobileUserRole;
  apiOrigin: string;
  token: string;
  resellerId?: number;
  tenantId?: number;
}): MobileSession {
  return {
    role: input.role,
    apiOrigin: input.apiOrigin,
    token: input.token,
    resellerId: input.resellerId,
    tenantId: input.tenantId,
  };
}

export function formatBdt(amount: number): string {
  return `BDT ${Number(amount).toLocaleString('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

export function validateActivationInput(
  walletLoaded: boolean,
  subscriberId: string,
  amountInput: string
): { ok: true; subscriberId: string; amountBdt: number } | ValidationFailure {
  if (!walletLoaded) {
    return { ok: false, error: 'Wallet is not loaded yet.' };
  }

  const cleanSubId = subscriberId.trim();
  if (cleanSubId.length === 0) {
    return { ok: false, error: 'Subscriber ID is required.' };
  }

  const parsedAmount = Number(amountInput.trim());
  if (!Number.isFinite(parsedAmount) || parsedAmount < 1) {
    return { ok: false, error: 'Plan amount must be at least BDT 1.00.' };
  }

  return { ok: true, subscriberId: cleanSubId, amountBdt: parsedAmount };
}

export function validateTopupInput(
  walletLoaded: boolean,
  amountInput: string,
  referenceId: string,
  description: string
):
  | { ok: true; amountBdt: number; referenceId: string; description?: string }
  | ValidationFailure {
  if (!walletLoaded) {
    return { ok: false, error: 'Wallet is not loaded yet.' };
  }

  const parsedAmount = Number(amountInput.trim());
  if (!Number.isFinite(parsedAmount) || parsedAmount < 1) {
    return { ok: false, error: 'Top-up amount must be at least BDT 1.00.' };
  }

  const cleanRef = referenceId.trim();
  if (cleanRef.length < 3) {
    return {
      ok: false,
      error: 'Reference ID is required (minimum 3 characters).',
    };
  }

  const cleanDescription = description.trim();
  return {
    ok: true,
    amountBdt: parsedAmount,
    referenceId: cleanRef,
    description: cleanDescription.length > 0 ? cleanDescription : undefined,
  };
}
