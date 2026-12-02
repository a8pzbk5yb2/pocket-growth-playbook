import { SignedIn } from "@/components/pb/signed-in";
import { createFileRoute } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { EmptyState, MobileShell, PageBar, Pills, meta } from "@/components/pb/shell";
import { Status } from "@/components/panel/ui";
import { api, apiConfigured, errMessage, type ApiTransaction } from "@/lib/api";
import { inr } from "@/lib/demo-data";
import { fmtDate } from "@/lib/demo-store";
import { HISTORY_TABS, filterHistoryTransactions, type HistoryTab } from "@/lib/history";
import { usePreservedState } from "@/lib/navigation";
import { useMe } from "@/lib/use-me";

export const Route = createFileRoute("/history")({ head: () => meta("Transaction History", "All your Fruitgo wallet transactions."), component: () => <SignedIn title="Transaction History"><P /></SignedIn> });

type HistoryRow = {
  id: string;
  type: string;
  rawType?: ApiTransaction["rawType"];
  bucket?: ApiTransaction["bucket"];
  direction: "credit" | "debit";
  amount: number;
  ref: string;
  status: string;
  note?: string | null;
  date: string;
};

function P() {
  const { d, me } = useMe(); const real = apiConfigured();
  const [t, setT] = usePreservedState<HistoryTab>("history-tab", "Deposit");
  const q = useQuery({ queryKey: ["me-transactions"], queryFn: () => api.get<{ transactions: ApiTransaction[] }>("/me/transactions"), enabled: real, staleTime: 15_000 });
  const all: HistoryRow[] = real
    ? (q.data?.transactions ?? [])
    : d.transactions
        .filter(x => x.userId === me.id)
        .map(x => ({
          ...x,
          direction: x.direction ?? (x.type === "Withdrawal" || x.type === "Investment" ? "debit" as const : "credit" as const),
          ...(x.bucket ? { bucket: x.bucket } : {}),
        }));
  const rows = filterHistoryTransactions(all, t);
  return <MobileShell>
    <header className="pb-green-header"><PageBar title="Transaction History" backTo="/wallet" /></header>
    <main className="pb-content">
      <Pills items={HISTORY_TABS} value={t} onChange={setT} />
      {real && q.isLoading ? <p className="py-6 text-center text-sm text-muted-foreground">Loading…</p>
        : real && q.isError ? <p role="alert" className="py-6 text-center text-sm text-destructive">{errMessage(q.error)}</p>
        : rows.length ? <ul className="space-y-2">{rows.map(x => <li key={x.id} className="flex items-center justify-between gap-3 rounded-2xl bg-card p-3 text-sm shadow-card">
          <div className="min-w-0 flex-1"><p className="truncate font-semibold">{x.type}</p>{x.note && <p className="truncate text-[11px] text-muted-foreground">{x.note}</p>}<p className="text-xs text-muted-foreground">{x.ref} · {fmtDate(x.date, true)}</p></div>
          <div className="shrink-0 text-right"><p className={`font-bold ${x.direction === "credit" ? "text-success" : ""}`}>{x.direction === "credit" ? "+" : "-"}{inr(x.amount)}</p><Status s={x.status} /></div></li>)}</ul>
        : <EmptyState text={`No ${t.toLowerCase()} transactions yet.`} />}
    </main>
  </MobileShell>;
}
