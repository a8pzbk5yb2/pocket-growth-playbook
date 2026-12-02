import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import type { ReactNode } from "react";
import { Investments, formatClaimCountdown } from "@/routes/investments";

const getMock = vi.fn();
const postMock = vi.fn();
const invalidateSpy = vi.fn();

vi.mock("@tanstack/react-router", () => ({
  createFileRoute: () => () => ({}),
  Link: ({ children, to, className }: { children: ReactNode; to: string; className?: string }) => (
    <a href={to} className={className}>
      {children}
    </a>
  ),
}));

vi.mock("@/components/pb/signed-in", () => ({
  SignedIn: ({ children }: { children: ReactNode }) => <div>{children}</div>,
}));

vi.mock("@/components/pb/shell", () => ({
  MobileShell: ({ children }: { children: ReactNode }) => <div>{children}</div>,
  PageBar: ({ title }: { title: string }) => <header>{title}</header>,
  meta: () => ({}),
}));

vi.mock("@/lib/api", () => ({
  ApiError: class extends Error {
    constructor(public status: number, public code: string, message: string) {
      super(message);
    }
  },
  apiConfigured: () => true,
  invalidateMoneyQueries: (...args: unknown[]) => invalidateSpy(...args),
  errMessage: (e: unknown, fallback = "Something went wrong") => (e instanceof Error ? e.message : fallback),
  api: {
    get: (...args: unknown[]) => getMock(...args),
    post: (...args: unknown[]) => postMock(...args),
  },
}));

vi.mock("@/lib/use-me", () => ({
  useMe: () => ({
    d: { investments: [] },
    me: { id: "PB123456" },
  }),
}));

vi.mock("@/lib/demo-store", () => ({
  fmtDate: (s: string) => s,
  useLookups: () => ({ plan: () => undefined }),
}));

vi.mock("sonner", () => ({
  toast: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn() }),
}));

function renderWithQuery(ui: ReactNode) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={qc}>{ui}</QueryClientProvider>);
}

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe("My Investments manual daily claim", () => {
  it("formats claim cooldown countdown cleanly", () => {
    const base = Date.UTC(2026, 11, 3, 12, 0, 0);
    expect(formatClaimCountdown(null, base)).toBeNull();
    expect(formatClaimCountdown(new Date(base - 1000).toISOString(), base)).toBeNull();
    expect(formatClaimCountdown(new Date(base + (5 * 3600 + 20 * 60) * 1000).toISOString(), base)).toBe("5h 20m");
    expect(formatClaimCountdown(new Date(base + 15 * 60 * 1000).toISOString(), base)).toBe("15m");
  });

  it("lets user claim due daily income, resets 24h cooldown, and distinguishes locked/completed plans", async () => {
    const nextFuture = new Date(Date.now() + (23 * 3600 + 15 * 60) * 1000).toISOString();
    const afterClaimNext = new Date(Date.now() + 24 * 3600 * 1000).toISOString();

    let inv1 = {
      id: "INV101",
      planId: "2",
      planName: "Silver Plan",
      amount: 500,
      daily: 60,
      duration: 30,
      daysCredited: 0,
      start: "2026-12-01T00:00:00Z",
      status: "active" as const,
      canClaim: true,
      nextClaimAt: "2026-12-02T00:00:00Z",
    };

    getMock.mockImplementation(() =>
      Promise.resolve({
        investments: [
          inv1,
          {
            id: "INV102",
            planId: "1",
            planName: "Basic Plan",
            amount: 100,
            daily: 10,
            duration: 30,
            daysCredited: 1,
            start: "2026-12-02T00:00:00Z",
            status: "active",
            canClaim: false,
            nextClaimAt: nextFuture,
          },
          {
            id: "INV103",
            planId: "3",
            planName: "Gold Plan",
            amount: 1000,
            daily: 130,
            duration: 15,
            daysCredited: 15,
            start: "2026-11-01T00:00:00Z",
            status: "completed",
            canClaim: false,
            nextClaimAt: null,
          },
        ],
      }),
    );

    postMock.mockImplementation(() => {
      inv1 = { ...inv1, daysCredited: 1, canClaim: false, nextClaimAt: afterClaimNext };
      return Promise.resolve({
        investment: inv1,
        wallet: { depositBalance: 0, withdrawableBalance: 60, availableBalance: 60, totalDeposited: 500, totalEarned: 60, totalWithdrawn: 0 },
        claimedAmount: 60,
        day: 1,
      });
    });

    renderWithQuery(<Investments />);

    const claimBtn = await screen.findByRole("button", { name: /Claim ₹60/i });
    expect(claimBtn).toBeEnabled();
    expect(screen.getByRole("button", { name: /Next claim in 23h/i })).toBeDisabled();
    expect(screen.getByText("All 15 days claimed")).toBeTruthy();

    fireEvent.click(claimBtn);

    await waitFor(() => expect(postMock).toHaveBeenCalledWith("/me/investments/INV101/claim"));
    expect(invalidateSpy).toHaveBeenCalled();
    await waitFor(() => expect(screen.getAllByText("1/30 days")).toHaveLength(2));
    expect(screen.queryByRole("button", { name: /Claim ₹60/i })).toBeNull();
    expect(await screen.findByRole("button", { name: /Next claim in 24h 0m|Next claim in 23h 59m/i })).toBeDisabled();
  });
});

