import { z } from "zod";
import type { WithdrawalSettings } from "./api";

export const withdrawalAmountSchema = z.string().regex(/^\d{1,7}(?:\.\d{1,2})?$/, "Use a positive amount with at most two decimal places");
export function withdrawalCalculation(amount: string, settings: WithdrawalSettings) {
  const parsed = withdrawalAmountSchema.safeParse(amount);
  if (!parsed.success) return null;
  const [whole = "0", fraction = ""] = parsed.data.split(".");
  const amountPaise = Number(whole) * 100 + Number(fraction.padEnd(2, "0"));
  const bps = settings.feeEnabled ? settings.feeBasisPoints : 0;
  if (!Number.isInteger(bps) || bps < 0 || bps > 10000 || amountPaise <= 0) return null;
  const feePaise = Math.floor((amountPaise * bps + 5000) / 10000);
  return { amountPaise, feePaise, netPaise: amountPaise - feePaise, feeBasisPoints: bps };
}
export function withdrawalValidation(amount: string, balance: number, settings: WithdrawalSettings): string | null {
  const c = withdrawalCalculation(amount, settings);
  if (!c || c.netPaise <= 0) return "Enter a valid withdrawal amount";
  if (c.amountPaise < Math.round(settings.minimum * 100)) return `Minimum withdrawal is ₹${settings.minimum}`;
  if (c.amountPaise > Math.round(settings.maximum * 100)) return `Maximum withdrawal is ₹${settings.maximum}`;
  if (c.amountPaise > Math.round(balance * 100)) return "Amount exceeds your withdrawable balance";
  return null;
}
export const withdrawalStatusLabel = (status: string) => ({ PENDING_ADMIN_APPROVAL: "Pending Admin Approval", API_UNKNOWN: "Needs Verification" }[status] ?? status.toLowerCase().replaceAll("_", " "));