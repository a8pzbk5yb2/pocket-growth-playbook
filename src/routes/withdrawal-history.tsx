import { createFileRoute } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { Clock, Eye } from "lucide-react";
import { useState } from "react";
import { Button } from "@/components/ui/button";
import { MobileShell, PageBar, meta } from "@/components/pb/shell";
import { SignedIn } from "@/components/pb/signed-in";
import { WithdrawalDetails } from "@/components/pb/withdrawal-detail";
import { api, errMessage, type ApiWithdrawal, WITHDRAWAL_STATUSES } from "@/lib/api";
import { inr } from "@/lib/demo-data";
import { withdrawalStatusLabel } from "@/lib/withdrawal";
export const Route = createFileRoute("/withdrawal-history")({ head: () => meta("Withdrawal History", "Track FruitGo withdrawal approval, bank payouts, processing fees and full refunds."), component: () => <SignedIn title="Withdrawal History"><WithdrawalHistory/></SignedIn> });
function WithdrawalHistory() {
  const [id,setId]=useState<string|null>(null); const [status,setStatus]=useState("all");
  const q=useQuery({queryKey:["me-withdrawals"],queryFn:()=>api.get<{withdrawals:ApiWithdrawal[]}>("/me/withdrawals"),refetchInterval:15_000,retry:false});
  const rows=(q.data?.withdrawals??[]).filter(w=>status==="all"||w.status===status);
  return <MobileShell nav={false}><header className="pb-green-header"><PageBar title="Withdrawal History" backTo="/wallet"/></header><main className="pb-content">
    <select aria-label="Withdrawal status" className="mb-4 h-10 w-full rounded-xl border bg-card px-3 text-sm" value={status} onChange={e=>setStatus(e.target.value)}><option value="all">All Withdrawals</option>{WITHDRAWAL_STATUSES.map(s=><option value={s} key={s}>{withdrawalStatusLabel(s)}</option>)}</select>
    {q.isLoading && <p className="text-center text-sm text-muted-foreground">Loading withdrawals…</p>}{q.isError && <p role="alert" className="text-sm text-destructive">{errMessage(q.error)}</p>}
    {!q.isLoading&&!q.isError&&!rows.length && <div className="py-12 text-center text-muted-foreground"><Clock className="mx-auto mb-3 size-8"/><p>No withdrawals match this status.</p></div>}
    <div className="space-y-3">{rows.map(w=><article key={w.id} className="rounded-2xl border bg-card p-4 shadow-card"><div className="mb-3 flex items-start justify-between gap-2"><div className="min-w-0"><p className="break-all text-xs font-bold">{w.id}</p><p className="mt-1 text-xs text-muted-foreground">{new Date(w.date).toLocaleString("en-IN")}</p></div><span className={`shrink-0 rounded-full px-2 py-1 text-[10px] font-bold capitalize ${w.status==="SUCCESS"?"bg-primary/10 text-primary":w.status==="FAILED"||w.status==="REJECTED"?"bg-destructive/10 text-destructive":"bg-muted text-muted-foreground"}`}>{withdrawalStatusLabel(w.status)}</span></div><div className="grid grid-cols-3 gap-2 text-xs"><div><p className="text-muted-foreground">Requested</p><b>{inr(w.amount)}</b></div><div><p className="text-muted-foreground">Fee ({w.feePercent??0}%)</p><b>{inr(w.feeAmount??0)}</b></div><div><p className="text-muted-foreground">Bank Payout</p><b className="text-primary">{inr(w.netPayout??w.amount)}</b></div></div><p className="mt-3 text-xs text-muted-foreground">{w.bankName} · {w.accountNumber}</p>{w.gatewayTransactionId&&<p className="mt-1 break-all text-xs">MXPay: {w.gatewayTransactionId}</p>}{w.note&&<p className="mt-2 text-xs">{w.note}</p>}<Button variant="ghost" size="sm" className="mt-2 w-full text-primary" onClick={()=>setId(w.id)}><Eye/>View Details</Button></article>)}</div>
  </main><WithdrawalDetails id={id} onClose={()=>setId(null)}/></MobileShell>;
}
