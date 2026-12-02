import type { ApiTransaction } from "./api";

export const HISTORY_TABS = ["Deposit", "Withdrawal", "Other Income"] as const;
export type HistoryTab = (typeof HISTORY_TABS)[number];

type FilterableTx = {
  type: string;
  rawType?: ApiTransaction["rawType"];
  bucket?: ApiTransaction["bucket"];
};

function isDeposit(tx: FilterableTx): boolean {
  if (tx.rawType === "deposit") return true;
  if (tx.rawType === "admin_adjust") return tx.bucket === "deposit";
  return !tx.rawType && (tx.type === "Deposit" || (tx.type === "Adjustment" && tx.bucket === "deposit"));
}

function isWithdrawal(tx: FilterableTx): boolean {
  return tx.rawType ? tx.rawType === "withdrawal" : tx.type === "Withdrawal";
}

/** Filters wallet history items into Deposit, Withdrawal, or Other Income buckets. */
export function filterHistoryTransactions<T extends FilterableTx>(rows: readonly T[], tab: HistoryTab): T[] {
  if (tab === "Deposit") return rows.filter(isDeposit);
  if (tab === "Withdrawal") return rows.filter(isWithdrawal);
  return rows.filter(tx => !isDeposit(tx) && !isWithdrawal(tx));
}
