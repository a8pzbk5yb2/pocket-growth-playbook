import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import type { ReactNode } from "react";
import { Deposit, derivePlanRechargeAmounts } from "@/routes/deposit";
import { cooldownFromApiError, formatDepositCooldownRemaining, resolveDepositCooldown } from "@/lib/deposit";

const getMock = vi.fn();
const postMock = vi.fn();
const navMock = vi.fn();

vi.mock("@tanstack/react-router", () => ({
  createFileRoute: () => () => ({}),
  useNavigate: () => navMock,
  Link: ({ children, to, className }: { children: ReactNode; to: string; className?: string }) => (
    <a href={to} className={className}>
      {children}
    </a>
  ),
}));

vi.mock("@/components/pb/shell", () => ({
  GreenHeader: ({ title }: { title: string }) => <header>{title}</header>,
  MobileShell: ({ children }: { children: ReactNode }) => <div>{children}</div>,
  meta: () => ({}),
}));

vi.mock("@/lib/api", () => ({
  ApiError: class extends Error {
    constructor(public status: number, public code: string, message: string, public fields: Record<string, string> = {}) {
      super(message);
    }
  },
  apiConfigured: () => true,
  invalidateMoneyQueries: vi.fn(),
  errMessage: (e: unknown, fallback = "Something went wrong") => (e instanceof Error ? e.message : fallback),
  api: {
    get: (...args: unknown[]) => getMock(...args),
    post: (...args: unknown[]) => postMock(...args),
  },
}));

vi.mock("sonner", () => ({
  toast: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn() }),
}));

function renderWithQuery(ui: ReactNode) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={qc}>{ui}</QueryClientProvider>);
}

const originalLocation = window.location;

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
  Object.defineProperty(window, "location", { value: originalLocation, configurable: true });
});

describe("Deposit page & plan-driven amounts", () => {
  it("derives sorted unique active plan prices within deposit bounds", () => {
    expect(
      derivePlanRechargeAmounts([
        { price: 1500, status: "active" },
        { price: 500, status: "active" },
        { price: 500, status: "active" },
        { price: 50, status: "active" },
        { price: 900000, status: "active" },
        { price: 999, status: "inactive" },
        { price: 250, status: "active" },
      ]),
    ).toEqual([250, 500, 1500]);

    expect(derivePlanRechargeAmounts([])).toEqual([100, 500, 1000, 2000]);
  });

  it("hides MXPay branding and displays quick recharge buttons matching active plans", async () => {
    getMock.mockImplementation((path: string) => {
      if (path === "/me/wallet") {
        return Promise.resolve({
          wallet: { depositBalance: 0, withdrawableBalance: 0, availableBalance: 0, totalDeposited: 0, totalEarned: 0, totalWithdrawn: 0 },
          bankAccounts: [],
          recentTransactions: [],
        });
      }
      if (path === "/plans") {
        return Promise.resolve({
          plans: [
            { id: "1", name: "Starter", icon: "zap", price: 250, daily: 25, duration: 30, description: "", status: "active", sortOrder: 1 },
            { id: "2", name: "Growth", icon: "star", price: 750, daily: 80, duration: 30, description: "", status: "active", sortOrder: 2 },
            { id: "3", name: "Paused", icon: "crown", price: 999, daily: 100, duration: 30, description: "", status: "inactive", sortOrder: 3 },
            { id: "4", name: "Wealth", icon: "crown", price: 1500, daily: 170, duration: 45, description: "", status: "active", sortOrder: 4 },
            { id: "5", name: "VIP", icon: "gem", price: 3000, daily: 360, duration: 60, description: "", status: "active", sortOrder: 5 },
          ],
        });
      }
      return Promise.resolve({});
    });

    postMock.mockResolvedValue({
      deposit: { id: "DEP101", amount: 1500, method: "MXPay", gatewayOrderNo: null, platformId: null, paymentLink: "https://pay.example/DEP101", status: "pending", date: "2026-12-02T00:00:00Z", paidAt: null },
      paymentLink: "https://pay.example/DEP101",
    });

    const assignSpy = vi.fn();
    Object.defineProperty(window, "location", {
      value: { search: "", assign: assignSpy },
      configurable: true,
    });

    renderWithQuery(<Deposit />);

    expect(await screen.findByText("Supported Payment Options:")).toBeTruthy();
    expect(screen.queryByText(/MXPay/i)).toBeNull();
    expect(screen.getByText("UPI")).toBeTruthy();
    expect(screen.getByText("Google Pay / PhonePe / Paytm")).toBeTruthy();
    expect(screen.queryByText("Bank Transfer")).toBeNull();
    expect(screen.queryByText("Debit / Credit Card")).toBeNull();
    expect(screen.queryByText("Wallet")).toBeNull();
    expect(screen.getByText(/important payment notice/i)).toBeTruthy();
    expect(screen.getByText(/महत्वपूर्ण सूचना/)).toBeTruthy();
    expect(
      screen.getByText(/if any payment gets stuck, please do not panic and do not create multiple orders/i),
    ).toBeTruthy();
    expect(screen.getByText(/makes it difficult for us to verify and check your order/i)).toBeTruthy();
    expect(screen.getByText(/यदि आपका कोई पेमेंट अटक जाता है.*घबराएँ नहीं.*बार-बार नया ऑर्डर न बनाएँ/)).toBeTruthy();
    expect(screen.getByText(/ऑर्डर की जांच करने में समस्या आती है/)).toBeTruthy();

    expect(await screen.findByRole("button", { name: "₹250" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "₹750" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "₹1,500" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "₹3,000" })).toBeTruthy();
    expect(screen.queryByRole("button", { name: "₹999" })).toBeNull();
    expect(screen.queryByRole("button", { name: "₹5,000" })).toBeNull();

    const input = screen.getByLabelText("Enter Amount") as HTMLInputElement;
    await waitFor(() => expect(input.value).toBe("250"));

    fireEvent.click(screen.getByRole("button", { name: "₹1,500" }));
    expect(input.value).toBe("1500");

    fireEvent.click(screen.getByRole("button", { name: "Proceed to Pay" }));
    await waitFor(() => expect(postMock).toHaveBeenCalledWith("/me/deposits", { amount: 1500 }));
    expect(await screen.findByRole("link", { name: "Open payment checkout" })).toBeTruthy();
    expect(screen.queryByText(/MXPay/i)).toBeNull();
  });

  it("pre-fills amount from ?amount= query parameter", async () => {
    Object.defineProperty(window, "location", {
      value: { search: "?amount=1000", assign: vi.fn() },
      configurable: true,
    });
    getMock.mockImplementation((path: string) => {
      if (path === "/me/wallet") {
        return Promise.resolve({ wallet: { depositBalance: 0, withdrawableBalance: 0, availableBalance: 0, totalDeposited: 0, totalEarned: 0, totalWithdrawn: 0 }, bankAccounts: [], recentTransactions: [] });
      }
      if (path === "/plans") {
        return Promise.resolve({
          plans: [
            { id: "1", name: "Basic", icon: "zap", price: 100, daily: 10, duration: 30, description: "", status: "active", sortOrder: 1 },
            { id: "2", name: "Gold", icon: "crown", price: 1000, daily: 130, duration: 45, description: "", status: "active", sortOrder: 2 },
          ],
        });
      }
      return Promise.resolve({});
    });

    renderWithQuery(<Deposit />);
    const input = screen.getByLabelText("Enter Amount") as HTMLInputElement;
    expect(input.value).toBe("1000");
    expect(await screen.findByRole("button", { name: "₹1,000" })).toBeTruthy();
    expect(input.value).toBe("1000");
  });

  it("evaluates 1-hour pending deposit cooldown rules accurately", () => {
    const baseMs = Date.parse("2026-12-11T18:00:00Z");

    // Server cooldown uses remainingSeconds anchored to fetchedAtMs (immune to skewed client clock)
    const serverLocked = resolveDepositCooldown(
      {
        deposits: [],
        cooldown: {
          blocked: true,
          orderId: "DEP_SRV",
          amount: 500,
          availableAt: "2026-12-11T22:00:00Z", // skewed clock simulation
          remainingSeconds: 1800,
        },
      },
      baseMs + 30_000,
      baseMs,
    );
    expect(serverLocked?.orderId).toBe("DEP_SRV");
    expect(serverLocked?.remainingMs).toBe(1770_000);
    expect(formatDepositCooldownRemaining(1770_000)).toBe("29m 30s");

    // Unlocked once server remainingSeconds elapses
    expect(
      resolveDepositCooldown(
        {
          deposits: [],
          cooldown: { blocked: true, orderId: "DEP_SRV", availableAt: "2026-12-11T19:00:00Z", remainingSeconds: 60 },
        },
        baseMs + 60_000,
        baseMs,
      ),
    ).toBeNull();

    // Fallback when cooldown field is omitted inspects pending deposits only
    const pendingDeposit = {
      id: "DEP_PEND",
      amount: 500,
      method: "MXPay",
      gatewayOrderNo: null,
      platformId: null,
      paymentLink: null,
      status: "pending" as const,
      date: "2026-12-11T17:45:00Z",
      paidAt: null,
    };
    const fallbackLocked = resolveDepositCooldown({ deposits: [pendingDeposit] }, baseMs);
    expect(fallbackLocked?.orderId).toBe("DEP_PEND");
    expect(fallbackLocked?.remainingMs).toBe(45 * 60 * 1000);

    // Explicitly null cooldown means no lock; completed/failed deposits do not lock
    expect(resolveDepositCooldown({ deposits: [pendingDeposit], cooldown: null }, baseMs)).toBeNull();
    expect(resolveDepositCooldown({ deposits: [{ ...pendingDeposit, status: "success" }] }, baseMs)).toBeNull();
    expect(resolveDepositCooldown({ deposits: [{ ...pendingDeposit, status: "failed" }] }, baseMs)).toBeNull();
    expect(
      resolveDepositCooldown({ deposits: [{ ...pendingDeposit, date: "2026-12-11T17:00:00Z" }] }, baseMs),
    ).toBeNull();

    const parsedErr = cooldownFromApiError(
      { code: "pending_deposit_exists", fields: { orderId: "DEP_409", remainingSeconds: "900" } },
      baseMs,
    );
    expect(parsedErr?.orderId).toBe("DEP_409");
    expect(parsedErr?.remainingMs).toBe(900_000);
  });

  it("blocks new order for 1 hour when pending deposit exists and shows Customer Support link", async () => {
    getMock.mockImplementation((path: string) => {
      if (path === "/me/wallet") {
        return Promise.resolve({ wallet: { depositBalance: 0, withdrawableBalance: 0, availableBalance: 0, totalDeposited: 0, totalEarned: 0, totalWithdrawn: 0 }, bankAccounts: [], recentTransactions: [] });
      }
      if (path === "/plans") {
        return Promise.resolve({ plans: [{ id: "1", name: "Starter", icon: "zap", price: 500, daily: 50, duration: 30, description: "", status: "active", sortOrder: 1 }] });
      }
      if (path === "/me/deposits") {
        return Promise.resolve({
          deposits: [
            { id: "DEP9001", amount: 500, method: "MXPay", gatewayOrderNo: null, platformId: null, paymentLink: null, status: "pending", date: "2026-12-11T17:45:00Z", paidAt: null },
          ],
          cooldown: {
            blocked: true,
            orderId: "DEP9001",
            amount: 500,
            availableAt: "2026-12-11T18:45:00Z",
            remainingSeconds: 2700,
          },
        });
      }
      return Promise.resolve({});
    });

    renderWithQuery(<Deposit />);

    const alert = await screen.findByRole("alert");
    expect(alert.textContent).toContain("DEP9001");
    expect(alert.textContent).toMatch(/after 1 hour/i);
    expect(alert.textContent).toMatch(/contact customer support/i);
    expect(alert.textContent).toMatch(/1 घंटे बाद/);
    expect(alert.textContent).toMatch(/कस्टमर सपोर्ट से संपर्क करें/);

    const supportLink = screen.getByRole("link", { name: /customer support/i });
    expect(supportLink.getAttribute("href")).toBe("/support");

    const submitBtn = screen.getByRole("button", { name: /wait 1 hour/i }) as HTMLButtonElement;
    expect(submitBtn.disabled).toBe(true);
    fireEvent.click(submitBtn);
    expect(postMock).not.toHaveBeenCalled();
  });

  it("shows Customer Support cooldown banner if POST /me/deposits returns 409 pending_deposit_exists", async () => {
    const apiMod = await import("@/lib/api");
    getMock.mockImplementation((path: string) => {
      if (path === "/me/wallet") {
        return Promise.resolve({ wallet: { depositBalance: 0, withdrawableBalance: 0, availableBalance: 0, totalDeposited: 0, totalEarned: 0, totalWithdrawn: 0 }, bankAccounts: [], recentTransactions: [] });
      }
      if (path === "/plans") {
        return Promise.resolve({ plans: [{ id: "1", name: "Starter", icon: "zap", price: 500, daily: 50, duration: 30, description: "", status: "active", sortOrder: 1 }] });
      }
      if (path === "/me/deposits") {
        return Promise.resolve({ deposits: [], cooldown: null });
      }
      return Promise.resolve({});
    });
    postMock.mockRejectedValueOnce(
      new apiMod.ApiError(
        409,
        "pending_deposit_exists",
        "You already have a pending deposit order (DEP9002). A new order can be created after 1 hour (59 minutes remaining). Please contact Customer Support.",
        { orderId: "DEP9002", remainingSeconds: "3540" },
      ),
    );

    renderWithQuery(<Deposit />);
    const payBtn = await screen.findByRole("button", { name: "Proceed to Pay" });
    fireEvent.click(payBtn);

    const alert = await screen.findByRole("alert");
    expect(alert.textContent).toContain("DEP9002");
    expect(screen.getByRole("link", { name: /customer support/i }).getAttribute("href")).toBe("/support");
    expect((screen.getByRole("button", { name: /wait 1 hour/i }) as HTMLButtonElement).disabled).toBe(true);
  });
});
