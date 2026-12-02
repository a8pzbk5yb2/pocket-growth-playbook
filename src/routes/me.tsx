import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import {
  ArrowUpFromLine,
  Bell,
  Briefcase,
  CalendarCheck,
  ChevronRight,
  Crown,
  Gift,
  KeyRound,
  Landmark,
  LogOut,
  Smartphone,
  TrendingUp,
  Users,
  Wallet,
} from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import avatar from "@/assets/powerbank-avatar.webp.asset.json";
import { PageBar, MobileShell, meta } from "@/components/pb/shell";
import { BankAccountsManager } from "@/components/panel/bank-accounts";
import { ApiError, api, apiConfigured, type ApiBankAccount, type ApiDashboard, type ApiTransaction, type ApiWallet } from "@/lib/api";
import { inr, user } from "@/lib/demo-data";
import { useDemo } from "@/lib/demo-store";

export const Route = createFileRoute("/me")({
  head: () => meta("Profile", "Your Fruitgo profile, wallet stats and account settings."),
  component: Me,
});

export function Me() {
  const real = apiConfigured();
  const nav = useNavigate();
  const qc = useQueryClient();
  const d = useDemo();
  const [bankOpen, setBankOpen] = useState(false);

  const dashQ = useQuery({
    queryKey: ["me-dashboard"],
    queryFn: () => api.get<ApiDashboard>("/me/dashboard"),
    enabled: real,
    retry: false,
    staleTime: 30_000,
  });
  const walletQ = useQuery({
    queryKey: ["me-wallet"],
    queryFn: () => api.get<{ wallet: ApiWallet; bankAccounts: ApiBankAccount[]; recentTransactions: ApiTransaction[] }>("/me/wallet"),
    enabled: real && !dashQ.isError,
    retry: false,
    staleTime: 15_000,
  });
  const unauth = real && dashQ.isError && dashQ.error instanceof ApiError && dashQ.error.status === 401;

  const demoUser = !real && d.currentUserId ? d.users.find(u => u.id === d.currentUserId) : undefined;
  const displayName = real ? (dashQ.data?.user.name ?? "Member") : (demoUser?.name ?? user.name);
  const displayId = real ? (dashQ.data?.user.id ?? "—") : (demoUser?.id ?? user.id);
  const avatarSrc = (real && dashQ.data?.profile.avatarUrl) || avatar.url;
  const rawStatus = real ? (dashQ.data?.user.status ?? "active") : (demoUser?.status ?? "active");
  const statusLabel = `${rawStatus.charAt(0).toUpperCase()}${rawStatus.slice(1)} Member`;

  const liveWallet = dashQ.data?.wallet ?? walletQ.data?.wallet;
  const withdrawBalance = real ? (liveWallet?.withdrawableBalance ?? 0) : (demoUser?.balance ?? user.balance);
  const todayIncome = real ? (dashQ.data?.todayIncome ?? 0) : user.todayIncome;
  const rechargeBalance = real ? (liveWallet?.depositBalance ?? 0) : 0;
  const teamIncome = real ? (dashQ.data?.teamIncome ?? 0) : user.teamIncome;
  const totalProducts = real ? (dashQ.data?.totalInvested ?? 0) : user.totalProducts;
  const totalIncome = real ? (liveWallet?.totalEarned ?? 0) : user.earnings;

  const walletStats = [
    { label: "Withdraw Balance", value: withdrawBalance, icon: Wallet },
    { label: "Today Income", value: todayIncome, icon: CalendarCheck },
    { label: "Recharge Balance", value: rechargeBalance, icon: Smartphone },
    { label: "Team Income", value: teamIncome, icon: Users },
    { label: "Total Products", value: totalProducts, icon: Gift },
    { label: "Total Income", value: totalIncome, icon: TrendingUp },
  ] as const;

  const logout = () => {
    if (real) {
      void api.post("/auth/logout").catch(() => {});
      qc.clear();
    }
    d.logout();
    toast("Logged out");
    void nav({ to: "/login", replace: true });
  };

  return (
    <MobileShell activeTab="/me">
      <header className="rounded-b-[50%_20px] bg-gradient-to-br from-[#FF2538] via-[#D80C35] to-[#A90032] px-4 pb-14 text-white">
        <PageBar title="Me" />
      </header>
      {unauth ? (
        <main className="pb-content pt-6">
          <div className="rounded-2xl border border-[#FF2538]/15 bg-card p-6 text-center shadow-card">
            <h1 className="text-lg font-bold">Sign in to Fruitgo</h1>
            <p className="mt-1 text-sm text-muted-foreground">View your wallet, bank details, referrals, and investments.</p>
            <div className="mt-4 flex justify-center gap-3">
              <Button asChild className="rounded-full bg-gradient-to-r from-[#FF2538] to-[#A90032] text-white"><Link to="/login">Log In</Link></Button>
              <Button asChild variant="outline" className="rounded-full border-[#FF2538]/40 text-[#C40A33]"><Link to="/signup">Sign Up</Link></Button>
            </div>
          </div>
        </main>
      ) : (
        <>
          <div className="relative -mt-12 flex flex-col items-center text-center">
            <div className="h-[88px] w-[88px] overflow-hidden rounded-full border-[3.5px] border-white bg-[#FDECEF] shadow-[0_6px_18px_rgba(169,0,50,0.16)]">
              <img src={avatarSrc} alt={displayName} className="h-full w-full object-cover object-top" />
            </div>
            <h1 className="mt-2 text-xl font-extrabold tracking-tight text-foreground">{displayName}</h1>
            <p className="text-xs font-medium text-muted-foreground">User ID: {displayId}</p>
            <span className="mt-1.5 inline-flex items-center gap-1 rounded-full bg-gradient-to-r from-[#FF2538] to-[#A90032] px-3 py-0.5 text-[10.5px] font-semibold text-white shadow-xs">
              <Crown className="h-3 w-3" />
              {statusLabel}
            </span>
          </div>

          <main className="pb-content space-y-3.5 pt-3.5">
            <section
              aria-label="My Wallet"
              className="rounded-2xl border border-[#FF2538]/20 bg-gradient-to-b from-[#FFF5F7] to-[#FFF8F9] p-3.5 shadow-[0_6px_22px_rgba(169,0,50,0.06)] dark:border-primary/25 dark:from-card dark:to-card"
            >
              <Link to="/wallet" className="flex items-center justify-between pb-2.5 transition-opacity hover:opacity-85">
                <span className="flex items-center gap-2">
                  <span className="grid h-7 w-7 place-items-center rounded-lg bg-gradient-to-br from-[#FF2538] to-[#A90032] text-white shadow-xs">
                    <Wallet className="h-4 w-4" />
                  </span>
                  <span className="text-[15px] font-bold tracking-tight text-foreground">My Wallet</span>
                </span>
                <ChevronRight className="h-4 w-4 text-[#C40A33]" />
              </Link>

              <div className="grid grid-cols-3 border-y border-[#FF2538]/12">
                {walletStats.map(({ label, value, icon: Icon }, idx) => (
                  <div
                    key={label}
                    className={`px-1.5 py-2.5 ${idx % 3 !== 2 ? "border-r border-[#FF2538]/12" : ""} ${idx < 3 ? "border-b border-[#FF2538]/12" : ""}`}
                  >
                    <div className="flex items-center gap-1.5">
                      <Icon className="h-4 w-4 shrink-0 text-[#D90B35]" strokeWidth={2.2} />
                      <span className="text-[10px] font-semibold leading-tight text-muted-foreground sm:text-[10.5px]">{label}</span>
                    </div>
                    <p className="mt-1 truncate text-sm font-extrabold tracking-tight text-foreground tabular-nums">{inr(value)}</p>
                  </div>
                ))}
              </div>

              <div className="mt-3 grid grid-cols-2 gap-2.5">
                <Button
                  asChild
                  className="h-10 rounded-full border-0 bg-gradient-to-r from-[#FF2538] to-[#A90032] text-xs font-bold text-white shadow-[0_4px_12px_rgba(255,37,56,0.28)] hover:opacity-95"
                >
                  <Link to="/withdraw">
                    <ArrowUpFromLine className="h-4 w-4" />
                    Withdraw
                  </Link>
                </Button>
                <Button
                  asChild
                  variant="outline"
                  className="h-10 rounded-full border-[#FF2538]/55 bg-white text-xs font-bold text-[#C40A33] hover:bg-[#FFF0F3] hover:text-[#A90032] dark:bg-background"
                >
                  <Link to="/deposit">
                    <Smartphone className="h-4 w-4" />
                    Recharge
                  </Link>
                </Button>
              </div>
            </section>

            <nav
              aria-label="Account Menu"
              className="overflow-hidden rounded-2xl border border-[#FF2538]/15 bg-card px-3 shadow-[0_4px_18px_rgba(169,0,50,0.05)]"
            >
              <Button variant="ghost" asChild className="pb-menu-row [&>svg:first-child]:text-[#D90B35]">
                <Link to="/investments"><Briefcase /><span>My Investments</span><ChevronRight className="text-muted-foreground" /></Link>
              </Button>
              <Button variant="ghost" asChild className="pb-menu-row [&>svg:first-child]:text-[#D90B35]">
                <Link to="/gift-code"><Gift /><span>Gift Code</span><ChevronRight className="text-muted-foreground" /></Link>
              </Button>
              <Button
                variant="ghost"
                onClick={() => {
                  if (real) setBankOpen(true);
                  else toast("Sign in to manage saved bank accounts");
                }}
                className="pb-menu-row [&>svg:first-child]:text-[#D90B35]"
              >
                <Landmark /><span>Bank Accounts</span><ChevronRight className="text-muted-foreground" />
              </Button>
              <Button variant="ghost" asChild className="pb-menu-row [&>svg:first-child]:text-[#D90B35]">
                <Link to="/notifications"><Bell /><span>Notifications</span><ChevronRight className="text-muted-foreground" /></Link>
              </Button>
              <Button variant="ghost" asChild className="pb-menu-row [&>svg:first-child]:text-[#D90B35]">
                <Link to="/profile"><KeyRound /><span>Profile & Password</span><ChevronRight className="text-muted-foreground" /></Link>
              </Button>
              <Button variant="ghost" onClick={logout} className="pb-menu-row text-[#B80B33] [&>svg:first-child]:text-[#D90B35]">
                <LogOut /><span>Logout</span><ChevronRight className="text-[#D90B35]/70" />
              </Button>
            </nav>
          </main>

          {bankOpen && (
            <Dialog open onOpenChange={setBankOpen}>
              <DialogContent>
                <DialogHeader><DialogTitle>Bank Accounts</DialogTitle></DialogHeader>
                <BankAccountsManager accounts={walletQ.data?.bankAccounts ?? []} />
              </DialogContent>
            </Dialog>
          )}
        </>
      )}
    </MobileShell>
  );
}
