import { useState } from "react";
import { MessageCircle, Users, UserCheck, UserX } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Status } from "@/components/panel/ui";
import type { ApiDownline, ReferralLevel } from "@/lib/api";
import { inr } from "@/lib/demo-data";
import { fmtDate } from "@/lib/demo-store";
import { referralReminder } from "@/lib/referral-reminder";

export function DownlineMembers({ data, commission, reminders = false }: { data: ApiDownline; commission?: Record<ReferralLevel, number>; reminders?: boolean }) {
  const [level, setLevel] = useState<ReferralLevel>("B");
  const [status, setStatus] = useState<"All" | "Active" | "Inactive">("All");
  const [search, setSearch] = useState("");
  const stats = data.stats[level];
  const members = data.members[level].filter(m => (status === "All" || m.status === status.toLowerCase()) && `${m.name} ${m.id}`.toLowerCase().includes(search.toLowerCase()));
  return <div className="space-y-4">
    <div className="grid grid-cols-3 gap-2" role="group" aria-label="Referral level">{(["B", "C", "D"] as const).map(l => <Button key={l} variant={l === level ? "default" : "outline"} aria-pressed={l === level} onClick={() => setLevel(l)}>Level {l}</Button>)}</div>
    <div className="grid grid-cols-3 gap-2">{[{ label: "Total", value: stats.total, icon: Users }, { label: "Active", value: stats.active, icon: UserCheck }, { label: "Inactive", value: stats.inactive, icon: UserX }].map(({ label, value, icon: Icon }) => <div key={label} className="pb-stat !min-h-24"><Icon /><p className="pb-stat-label">{label}</p><p className="pb-stat-value">{value}</p></div>)}</div>
    {commission && <div className="flex items-center justify-between border-b py-3"><div><p className="text-sm font-semibold">Level {level} Commission</p><p className="text-xs text-muted-foreground">{({ B: 8, C: 4, D: 2 })[level]}% of daily investment earnings</p></div><strong className="text-success">{inr(commission[level])}</strong></div>}
    {!reminders && <div className="flex flex-wrap gap-x-6 gap-y-2 text-sm"><p>Downline invested <strong>{inr(stats.invested)}</strong></p><p>Investment earnings <strong>{inr(stats.earned)}</strong></p><p>Valid users <strong>{stats.active} / {stats.total}</strong></p></div>}
    <div className="grid grid-cols-3 gap-2" role="group" aria-label="Member activity">{(["All", "Active", "Inactive"] as const).map(s => <Button key={s} variant={status === s ? "default" : "outline"} aria-pressed={status === s} onClick={() => setStatus(s)}>{s}</Button>)}</div>
    <Input aria-label="Search downline members" placeholder="Search name or user ID" value={search} onChange={e => setSearch(e.target.value)} />
    <ul className="space-y-3">{members.map(m => <li key={m.id} className="rounded-2xl border bg-card p-4 shadow-card"><div className="flex items-start justify-between gap-3"><div className="min-w-0"><p className="break-words font-semibold">{m.name}</p><p className="text-xs text-muted-foreground">{m.id} · {fmtDate(m.joined)}</p></div><Status s={m.status} /></div><div className="mt-3 flex flex-wrap gap-4 text-xs"><p>Invested <strong>{inr(m.invested)}</strong></p><p>Earned <strong>{inr(m.earned)}</strong></p></div>{reminders && m.status === "inactive" && <Button variant="outline" className="mt-3 w-full" onClick={() => { const url = referralReminder(m, `${window.location.origin}/plans`); if (url) window.open(url, "_blank", "noopener,noreferrer"); }} disabled={!referralReminder(m, "")} aria-label={`WhatsApp reminder for ${m.name}`}><MessageCircle />WhatsApp Reminder</Button>}</li>)}</ul>
    {!members.length && <p className="py-8 text-center text-sm text-muted-foreground">No {status === "All" ? "" : status.toLowerCase()} members in Level {level}.</p>}
  </div>;
}
