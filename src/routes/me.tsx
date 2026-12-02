import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import {
  ArrowUpFromLine,
  Bell,
  CalendarCheck,
  Check,
  ChevronLeft,
  ChevronRight,
  Copy,
  Crown,
  Gift,
  KeyRound,
  Landmark,
  LogOut,
  Settings,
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
import { MobileShell, meta } from "@/components/pb/shell";
import { BankAccountsManager } from "@/components/panel/bank-accounts";
import { ApiError, api, apiConfigured, type ApiBankAccount, type ApiDashboard, type ApiTransaction, type ApiWallet } from "@/lib/api";
import { inr, user } from "@/lib/demo-data";
import { useDemo } from "@/lib/demo-store";
import { useGoBack } from "@/lib/navigation";

export const Route = createFileRoute("/me")({
  head: () => meta("Profile", "Your Fruitgo profile, wallet stats and account settings."),
  component: Me,
});

export function Me() {
  const real = apiConfigured();
  const nav = useNavigate();
  const qc = useQueryClient();
  const d = useDemo();
  const goBack = useGoBack("/");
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

  const copyUserId = () => {
    void navigator.clipboard?.writeText(displayId);
    toast.success("User ID copied");
  };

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
    <MobileShell activeTab="/me" className="pb-me-ref relative isolate">
      {/* Ambient layered red/white background waves */}
      <div className="pointer-events-none absolute inset-0 -z-10 overflow-hidden" aria-hidden="true">
        <svg viewBox="0 0 430 900" preserveAspectRatio="none" className="h-full w-full">
          <defs>
            <linearGradient id="fgBgWave1" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#FF101B" stopOpacity="0.16" />
              <stop offset="100%" stopColor="#A90016" stopOpacity="0.88" />
            </linearGradient>
            <linearGradient id="fgBgWave2" x1="0%" y1="100%" x2="100%" y2="0%">
              <stop offset="0%" stopColor="#A90016" />
              <stop offset="60%" stopColor="#FF101B" />
              <stop offset="100%" stopColor="#FF5263" stopOpacity="0.7" />
            </linearGradient>
          </defs>
          <path d="M290 290 C370 250 420 270 430 330 L430 470 C375 430 335 370 290 290 Z" fill="url(#fgBgWave1)" opacity="0.28" />
          <path d="M-20 715 C110 780 280 795 450 725 L450 910 L-20 910 Z" fill="url(#fgBgWave2)" opacity="0.92" />
          <path d="M-20 755 C135 835 305 845 450 775 L450 910 L-20 910 Z" fill="#ffffff" opacity="0.22" />
        </svg>
      </div>

      {/* Full-width glossy red wave header */}
      <header className="relative overflow-hidden bg-gradient-to-br from-[#FF101B] via-[#DC061D] to-[#A90016] px-4 pb-16 pt-2 text-white">
        <svg
          viewBox="0 0 430 156"
          preserveAspectRatio="none"
          aria-hidden="true"
          className="pointer-events-none absolute inset-0 h-full w-full"
        >
          <defs>
            <linearGradient id="fgHeadSheen" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" stopColor="#ffffff" stopOpacity="0.24" />
              <stop offset="55%" stopColor="#ffffff" stopOpacity="0.06" />
              <stop offset="100%" stopColor="#ffffff" stopOpacity="0" />
            </linearGradient>
          </defs>
          <path d="M0 0 H430 V82 C335 128 195 142 0 70 Z" fill="url(#fgHeadSheen)" />
          <path d="M0 95 C95 62 195 138 430 58 V156 H0 Z" fill="#A90016" fillOpacity="0.45" />
          <path d="M0 112 C115 152 285 95 430 105 V156 H0 Z" fill="#ffffff" fillOpacity="0.32" />
          <path d="M0 120 C120 158 295 104 430 112 V156 H0 Z" fill="#fff8f9" />
        </svg>

        <div className="pb-me-dot-grid-light pointer-events-none absolute left-4 top-14 h-9 w-9 opacity-80" aria-hidden="true" />
        <div className="pb-me-dot-grid-light pointer-events-none absolute right-5 top-16 h-9 w-9 opacity-60" aria-hidden="true" />

        <div className="relative z-10 flex h-12 items-center justify-between">
          <Button
            type="button"
            variant="ghost"
            size="icon"
            onClick={goBack}
            aria-label="Back"
            className="text-white hover:bg-white/15 hover:text-white"
          >
            <ChevronLeft className="h-6 w-6" strokeWidth={2.4} />
          </Button>
          <h1 className="text-[17px] font-bold tracking-tight text-white">Me</h1>
          <Button
            asChild
            variant="ghost"
            size="icon"
            className="text-white hover:bg-white/15 hover:text-white"
          >
            <Link to="/profile" aria-label="Settings">
              <Settings className="h-[22px] w-[22px]" strokeWidth={2} />
            </Link>
          </Button>
        </div>
      </header>

      {unauth ? (
        <main className="pb-content relative z-10 -mt-6 pt-2">
          <div className="rounded-[22px] border border-[#FF101B]/15 bg-white/90 p-6 text-center shadow-[0_8px_24px_rgba(169,0,22,0.10)] backdrop-blur-md">
            <h2 className="text-lg font-bold text-neutral-900">Sign in to Fruitgo</h2>
            <p className="mt-1 text-sm text-neutral-600">View your wallet, bank details, referrals, and investments.</p>
            <div className="mt-4 flex justify-center gap-3">
              <Button asChild className="rounded-full bg-gradient-to-r from-[#FF101B] to-[#A90016] text-white shadow-[0_4px_14px_rgba(255,16,27,0.3)]">
                <Link to="/login">Log In</Link>
              </Button>
              <Button asChild variant="outline" className="rounded-full border-[#FF101B]/45 text-[#C8001A]">
                <Link to="/signup">Sign Up</Link>
              </Button>
            </div>
          </div>
        </main>
      ) : (
        <>
          {/* Profile Section with golden glowing border, crown, verified badge, copy ID, & lines */}
          <section className="relative z-10 -mt-14 px-4 text-center">
            <div className="pb-me-dot-grid pointer-events-none absolute right-5 top-12 h-11 w-11 opacity-75" aria-hidden="true" />

            <div className="relative mx-auto inline-block">
              <div className="pb-me-avatar-ring rounded-full p-[3px]">
                <div className="h-[86px] w-[86px] overflow-hidden rounded-full border-2 border-white bg-[#FDECEF]">
                  <img src={avatarSrc} alt={displayName} className="h-full w-full object-cover object-top" />
                </div>
              </div>
              <span
                aria-hidden="true"
                className="absolute -right-2.5 -top-2.5 grid h-8 w-8 rotate-[18deg] place-items-center rounded-full bg-gradient-to-br from-[#FFE56E] via-[#F5B01D] to-[#C87600] text-white shadow-[0_3px_10px_rgba(212,127,0,0.55)] ring-2 ring-white/80"
              >
                <Crown className="h-4 w-4 fill-white" strokeWidth={2} />
              </span>
            </div>

            <div className="mt-2 flex items-center justify-center gap-1.5">
              <h2 className="text-xl font-extrabold tracking-tight text-neutral-950">{displayName}</h2>
              <span
                title="Verified Member"
                aria-label="Verified Member"
                className="grid h-4 w-4 place-items-center rounded-full bg-gradient-to-br from-[#FF101B] to-[#A90016] text-white shadow-xs"
              >
                <Check className="h-2.5 w-2.5" strokeWidth={3.5} />
              </span>
            </div>

            <div className="mt-0.5 flex items-center justify-center gap-1.5 text-xs font-medium text-neutral-600">
              <span>User ID: {displayId}</span>
              <button
                type="button"
                onClick={copyUserId}
                aria-label="Copy User ID"
                className="inline-flex h-5 w-5 items-center justify-center rounded text-neutral-700 transition-colors hover:bg-[#FF101B]/10 hover:text-[#D9001B]"
              >
                <Copy className="h-3.5 w-3.5" />
              </button>
            </div>

            <div className="mt-2 flex items-center justify-center gap-2.5">
              <span className="h-px w-12 bg-gradient-to-r from-transparent to-[#FF101B]/55" aria-hidden="true" />
              <span className="pb-me-badge-pill inline-flex items-center gap-1.5 rounded-full px-3.5 py-0.5 text-[11px] font-bold text-white">
                <Crown className="h-3.5 w-3.5 fill-[#FFD95E] text-[#FFD95E]" />
                {statusLabel}
              </span>
              <span className="h-px w-12 bg-gradient-to-l from-transparent to-[#FF101B]/55" aria-hidden="true" />
            </div>
          </section>

          <main className="pb-content relative z-10 space-y-3 pt-3">
            {/* My Wallet Card */}
            <section
              aria-label="My Wallet"
              className="overflow-hidden rounded-[22px] border border-[#FF101B]/18 bg-white/85 shadow-[0_10px_26px_rgba(169,0,22,0.10)] backdrop-blur-md"
            >
              <div className="pb-me-wallet-head relative flex items-center justify-between overflow-hidden px-3 py-2 text-white">
                <span
                  aria-hidden="true"
                  className="pointer-events-none absolute -right-4 -top-4 h-16 w-40 rounded-full bg-white/10 blur-[1px]"
                />
                <div className="relative z-10 flex items-center gap-2.5">
                  <span className="grid h-8 w-8 place-items-center rounded-xl border border-white/30 bg-gradient-to-br from-[#FF3B45] to-[#B00018] shadow-sm">
                    <Wallet className="h-[18px] w-[18px] text-white" />
                  </span>
                  <span className="text-[15px] font-bold tracking-tight">My Wallet</span>
                </div>
                <Link
                  to="/wallet"
                  className="relative z-10 inline-flex items-center gap-0.5 text-xs font-semibold text-white/95 hover:text-white"
                >
                  View Details
                  <ChevronRight className="h-4 w-4" />
                </Link>
              </div>

              <div className="grid grid-cols-3 gap-2 bg-gradient-to-b from-[#FFF4F6]/90 to-[#FFF9FA]/95 p-2.5">
                {walletStats.map(({ label, value, icon: Icon }) => (
                  <div
                    key={label}
                    className="rounded-xl border border-[#FF101B]/10 bg-gradient-to-b from-white to-[#FFF7F8] px-2 py-2.5 shadow-[0_2px_10px_rgba(169,0,22,0.06)]"
                  >
                    <div className="flex items-center gap-1.5">
                      <Icon className="h-5 w-5 shrink-0 text-[#D9001B]" strokeWidth={2.2} />
                      <span className="text-[10px] font-semibold leading-tight text-neutral-900">{label}</span>
                    </div>
                    <p className="mt-1.5 truncate text-[14px] font-extrabold tracking-tight text-neutral-950 tabular-nums">
                      {inr(value)}
                    </p>
                  </div>
                ))}
              </div>
            </section>

            {/* Withdraw and Recharge Equal Pill Buttons */}
            <div className="grid grid-cols-2 gap-2.5">
              <Button
                asChild
                className="h-11 rounded-full border-0 bg-gradient-to-r from-[#FF101B] to-[#A90016] text-[13.5px] font-bold text-white shadow-[0_6px_16px_rgba(255,16,27,0.32)] hover:opacity-95"
              >
                <Link to="/withdraw">
                  <ArrowUpFromLine className="h-4 w-4" strokeWidth={2.5} />
                  Withdraw
                </Link>
              </Button>
              <Button
                asChild
                variant="outline"
                className="h-11 rounded-full border-[1.5px] border-[#C9001A] bg-white text-[13.5px] font-bold text-[#B80018] shadow-[0_4px_12px_rgba(169,0,22,0.07)] hover:bg-[#FFF2F4] hover:text-[#A90016]"
              >
                <Link to="/deposit">
                  <Smartphone className="h-4 w-4" strokeWidth={2.3} />
                  Recharge
                </Link>
              </Button>
            </div>

            {/* White Glass Menu Card */}
            <nav
              aria-label="Account Menu"
              className="divide-y divide-[#FF101B]/10 overflow-hidden rounded-[20px] border border-[#FF101B]/15 bg-white/88 shadow-[0_8px_22px_rgba(169,0,22,0.07)] backdrop-blur-md"
            >
              <Link to="/investments" className="pb-me-menu-row">
                <span className="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-gradient-to-br from-[#FF101B] to-[#A90016] text-white shadow-xs">
                  <Gift className="h-4 w-4" />
                </span>
                <span className="flex-1 text-left">My Investments</span>
                <ChevronRight className="h-4 w-4 text-neutral-900" />
              </Link>

              <Link to="/gift-code" className="pb-me-menu-row">
                <span className="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-gradient-to-br from-[#FF101B] to-[#A90016] text-white shadow-xs">
                  <Gift className="h-4 w-4" />
                </span>
                <span className="flex-1 text-left">Gift Code</span>
                <ChevronRight className="h-4 w-4 text-neutral-900" />
              </Link>

              <button
                type="button"
                onClick={() => {
                  if (real) setBankOpen(true);
                  else toast("Sign in to manage saved bank accounts");
                }}
                className="pb-me-menu-row"
              >
                <span className="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-gradient-to-br from-[#FF101B] to-[#A90016] text-white shadow-xs">
                  <Landmark className="h-4 w-4" />
                </span>
                <span className="flex-1 text-left">Bank Accounts</span>
                <ChevronRight className="h-4 w-4 text-neutral-900" />
              </button>

              <Link to="/notifications" className="pb-me-menu-row">
                <span className="grid h-7 w-7 shrink-0 place-items-center text-[#D9001B]">
                  <Bell className="h-5 w-5" strokeWidth={2.1} />
                </span>
                <span className="flex-1 text-left">Notifications</span>
                <ChevronRight className="h-4 w-4 text-neutral-900" />
              </Link>

              <Link to="/profile" className="pb-me-menu-row">
                <span className="grid h-7 w-7 shrink-0 place-items-center text-[#D9001B]">
                  <KeyRound className="h-5 w-5" strokeWidth={2.1} />
                </span>
                <span className="flex-1 text-left">Profile & Password</span>
                <ChevronRight className="h-4 w-4 text-neutral-900" />
              </Link>

              <button type="button" onClick={logout} className="pb-me-menu-row">
                <span className="grid h-7 w-7 shrink-0 place-items-center text-[#D9001B]">
                  <LogOut className="h-5 w-5" strokeWidth={2.1} />
                </span>
                <span className="flex-1 text-left">Logout</span>
                <ChevronRight className="h-4 w-4 text-neutral-900" />
              </button>
            </nav>
          </main>

          {bankOpen && (
            <Dialog open onOpenChange={setBankOpen}>
              <DialogContent>
                <DialogHeader>
                  <DialogTitle>Bank Accounts</DialogTitle>
                </DialogHeader>
                <BankAccountsManager accounts={walletQ.data?.bankAccounts ?? []} />
              </DialogContent>
            </Dialog>
          )}
        </>
      )}
    </MobileShell>
  );
}
