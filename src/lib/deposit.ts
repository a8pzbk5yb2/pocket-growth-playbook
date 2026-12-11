import type { ApiDeposit, ApiDepositCooldown, ApiError } from "@/lib/api";

export const DEPOSIT_PENDING_COOLDOWN_MS = 60 * 60 * 1000;

export type DepositCooldownState = {
  orderId: string;
  amount: number | null;
  availableAtMs: number;
  remainingMs: number;
};

/**
 * Resolves active 1-hour pending-deposit cooldown from `/me/deposits`.
 * Anchors server `remainingSeconds` to client fetch time to stay immune to client clock skew.
 */
export function resolveDepositCooldown(
  data: { deposits?: readonly ApiDeposit[]; cooldown?: ApiDepositCooldown | null } | undefined,
  nowMs = Date.now(),
  fetchedAtMs?: number,
): DepositCooldownState | null {
  if (!data) return null;

  const anchorMs = fetchedAtMs && fetchedAtMs > 0 ? fetchedAtMs : nowMs;
  const effectiveNowMs = Math.max(nowMs, anchorMs);

  if (data.cooldown?.blocked) {
    const remainingSec = Math.max(0, data.cooldown.remainingSeconds);
    const availableAtMs = anchorMs + remainingSec * 1000;
    const remainingMs = availableAtMs - effectiveNowMs;
    if (remainingMs <= 0) return null;
    return {
      orderId: data.cooldown.orderId,
      amount: data.cooldown.amount ?? null,
      availableAtMs,
      remainingMs,
    };
  }

  // Explicitly null `cooldown` from the server confirms no pending order is within cooldown.
  if (data.cooldown === null) return null;

  for (const dep of data.deposits ?? []) {
    if (dep.status !== "pending") continue;
    const createdAtMs = Date.parse(dep.date);
    if (!Number.isFinite(createdAtMs)) continue;
    const availableAtMs = createdAtMs + DEPOSIT_PENDING_COOLDOWN_MS;
    const remainingMs = availableAtMs - effectiveNowMs;
    if (remainingMs > 0) {
      return {
        orderId: dep.id,
        amount: Number.isFinite(dep.amount) ? dep.amount : null,
        availableAtMs,
        remainingMs,
      };
    }
  }
  return null;
}

/** Builds a cooldown state immediately when `POST /me/deposits` returns `409 pending_deposit_exists`. */
export function cooldownFromApiError(error: unknown, nowMs = Date.now()): DepositCooldownState | null {
  if (!error || typeof error !== "object") return null;
  const err = error as Partial<ApiError> & { fields?: Record<string, string> };
  if (err.code !== "pending_deposit_exists") return null;
  const fields = err.fields ?? {};
  const parsedSec = Number(fields["remainingSeconds"] ?? 0);
  const remainingSec = Number.isFinite(parsedSec) && parsedSec > 0 ? parsedSec : 3600;
  const availableAtMs = nowMs + remainingSec * 1000;
  return {
    orderId: fields["orderId"] ?? "",
    amount: null,
    availableAtMs,
    remainingMs: remainingSec * 1000,
  };
}

/** Formats remaining cooldown duration for countdown UI labels (e.g. `45m 00s`). */
export function formatDepositCooldownRemaining(remainingMs: number): string {
  const totalSeconds = Math.max(1, Math.ceil(remainingMs / 1000));
  const minutes = Math.floor(totalSeconds / 60);
  const seconds = totalSeconds % 60;
  if (minutes >= 60) return "60m 00s";
  return `${minutes}m ${String(seconds).padStart(2, "0")}s`;
}

