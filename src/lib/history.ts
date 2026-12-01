import type { ApiTransaction } from "./api";

export const HISTORY_TABS = ["Deposit", "Withdrawal", "Other Income"] as const;
export type HistoryTab = (typeof HISTORY_TABS)[number];

type FilterableTx = {
  type: string;
  rawType?: ApiTransaction["rawType"];
};

function isDeposit(tx: FilterableTx): boolean {
  return tx.rawType ? tx.rawType === "deposit" : tx.type === "Deposit";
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
