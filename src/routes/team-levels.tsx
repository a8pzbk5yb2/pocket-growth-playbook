import { createFileRoute, Link } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { ChevronLeft } from "lucide-react";
import { Button } from "@/components/ui/button";
import { MobileShell, meta } from "@/components/pb/shell";
import { SignedIn } from "@/components/pb/signed-in";
import { DownlineMembers } from "@/components/pb/downline-members";
import { api, apiConfigured, errMessage, type ApiReferrals } from "@/lib/api";
export const Route = createFileRoute("/team-levels")({ head: () => meta("Team Levels", "Your PowerBank level B, C and D members, active plans and referral commissions."), component: TeamLevels });
function TeamLevels() {
  const q = useQuery({ queryKey: ["me-referrals"], queryFn: () => api.get<ApiReferrals>("/me/referrals"), enabled: apiConfigured(), staleTime: 0, retry: false });
  return <SignedIn title="Team Levels"><MobileShell><header className="pb-green-header"><div className="pb-page-bar"><Button asChild variant="ghost" size="icon" className="text-primary-foreground"><Link to="/team" aria-label="Back to Team"><ChevronLeft /></Link></Button><h1>Team Levels</h1><span className="w-9" /></div></header><main className="pb-content pt-4">
    {q.isLoading && <p className="py-8 text-center">Loading members…</p>}
    {q.isError && <div role="alert" className="py-6 text-center text-destructive"><p>{errMessage(q.error)}</p><Button variant="outline" className="mt-3" onClick={() => void q.refetch()}>Retry</Button></div>}
    {q.data?.downline ? <DownlineMembers data={q.data.downline} {...(q.data.commissionByLevel ? { commission: q.data.commissionByLevel } : {})} reminders /> : !q.isLoading && !q.isError && <p className="py-8 text-center text-muted-foreground">Level details are not available yet.</p>}
  </main></MobileShell></SignedIn>;
}
