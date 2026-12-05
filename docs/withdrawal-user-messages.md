# User Messages During Withdrawal Request Flow

This document lists every verbatim message shown to a user across the withdrawal request lifecycle in FruitGo — from form validation and confirmation to notifications, Transaction History statuses, and bank payout settlement.

---

## 1. Withdraw Screen (`/withdraw`)

Source: `src/routes/withdraw.tsx`

- **Server disconnected / preview mode banner:**
  - `"Withdrawals are unavailable until the server is connected."`
- **Minimum / maximum limits text:**
  - `"Minimum: ₹<minimum> · Maximum: ₹<maximum>"` (or `"Loading…"` while fetching settings)
- **Amount placeholder:**
  - `"Min. ₹<minimum>"` (or `"Enter amount"`)
- **Primary action button:**
  - `"Review Withdrawal"` (changes to `"Please wait…"` while fetching quote)
- **Trust notice below submit button:**
  - `"Bank payout only after admin approval"`

---

## 2. Client-Side Validation Errors (`toast.error`)

Sources: `src/lib/withdrawal.ts`, `src/components/panel/bank-accounts.tsx`

Shown as error toasts when clicking **Review Withdrawal** (or inside the **Add Bank Account** modal if no bank is selected):

- **Invalid / zero net amount:** `"Enter a valid withdrawal amount"`
- **Invalid numeric format:** `"Use a positive amount with at most two decimal places"`
- **Below minimum limit:** `"Minimum withdrawal is ₹<minimum>"`
- **Above maximum limit:** `"Maximum withdrawal is ₹<maximum>"`
- **Exceeds withdrawable balance:** `"Amount exceeds your withdrawable balance"`
- **No bank selected:** Opens the **Add Bank Account** dialog automatically (`AddBankDialog`):
  - Bank validation errors:
    - `"Enter a valid bank name"`
    - `"Enter account holder name"`
    - `"Account holder name can only include letters, spaces, dots, hyphens or apostrophes"`
    - `"Enter a valid bank account number (6–34 digits)"`
    - `"Enter a valid 11-character IFSC code (e.g. SBIN0001234)"`
    - `"Preview mode — connect a backend server to save bank accounts."`
  - Bank added toast: `"Bank account added"`

---

## 3. Confirmation Popup (`Confirm Withdrawal` Dialog)

Source: `src/routes/withdraw.tsx`

Shown after server quote passes:

- **Dialog Title:** `"Confirm Withdrawal"`
- **Dialog Description:**
  - `"Your full requested amount is held until the bank payout completes. A rejected or failed payout receives a full refund."`
- **Breakdown Labels:**
  - `"Withdrawal Amount"`
  - `"Withdrawal Fee (<feePercent>%)"`
  - `"You Will Receive"`
  - `"Bank"`
  - `"Account"`
- **Dialog Buttons:** `"Cancel"` / `"Confirm Withdrawal"` (changes to `"Submitting…"` while sending)

---

## 4. Immediately After Successful Submission

Sources: `src/routes/withdraw.tsx`, `backend/api/v1/services/withdrawals.php`, `src/routes/history.tsx`

When `POST /me/withdrawals` succeeds:

1. **Success Toast (`toast.success`):**
   - `"Withdrawal submitted for admin approval"`
2. **Inline Confirmation Banner on `/withdraw` (`role="status"`):**
   - `"<WDR_ORDER_ID> is pending admin approval."`
3. **In-App Notification (`/notifications`):**
   - **Title:** `"Withdrawal <WDR_ORDER_ID>"`
   - **Body:** `"Your withdrawal request is pending admin approval."`
4. **Transaction History Entry (`/history` → Withdrawal tab):**
   - **Type:** `"Withdrawal"`
   - **Status Badge:** `pending`
   - **Note:** `"Withdrawal requested — full amount held pending admin approval"`
5. **Withdrawal Details Timeline (`Details` button in `/history`):**
   - **Description:** `"User submitted request — awaiting admin approval"`

---

## 5. Server-Side Rejection / Error Messages on Submit (`toast.error`)

Sources: `backend/api/v1/controllers/MoneyController.php`, `backend/api/v1/services/withdrawals.php`

Shown if the API rejects the quote or withdrawal submission:

- `"Enter a valid withdrawal amount"`
- `"Use a positive amount with at most two decimal places"`
- `"Amount must be within the withdrawal limits"`
- `"Net bank payout must be greater than zero"`
- `"Withdrawal fee settings are invalid"`
- `"Select a valid bank account"`
- `"Amount exceeds your withdrawable balance"`
- `"Unique request key is required"` / `"A unique request key is required"`
- `"Request key was already used for different details"`
- `"Withdrawal fee changed. Review the updated calculation before confirming."`
- `"Can't reach the server. Check your connection."` / `"Something went wrong. Please try again."` (network or fallback error via `src/lib/api.ts`)

---

## 6. Post-Submission Lifecycle Messages (Admin Review & Bank Payout)

Sources: `backend/api/v1/services/withdrawals.php`, `backend/api/v1/services/ledger.php`, `backend/api/v1/controllers/AdminMoneyController.php`, `src/routes/admin.index.tsx`, `src/components/pb/withdrawal-detail.tsx`, `src/lib/withdrawal.ts`

### A. Admin Approves & Sent to Payout Gateway (`APPROVED` / `PROCESSING`)
- **Transaction History Status Badge:** `processing`
- **Withdrawal Details Label (`Status` field):** `approved` / `processing`
- **Timeline Entries:**
  - `"Admin approved bank payout"`
  - `"MXPay accepted payout; awaiting verified final confirmation"`

### B. Uncertain Gateway Response (`API_UNKNOWN`)
- **Transaction History Status Badge:** `processing`
- **Withdrawal Details Label (`Status` field):** `"Needs Verification"`
- **Timeline / Note:**
  - `"Payout result is uncertain. Funds remain locked; verify status before any further action."`

### C. Bank Payout Succeeds (`SUCCESS`)
- **Transaction History Status Badge:** `success`
- **In-App Notification (`Withdrawal <WDR_ORDER_ID>`):**
  - `"Bank payout successful. Received ₹<netPayout>; processing fee ₹<earnedFee>."`
- **Timeline Fallback (when gateway returns no custom message):**
  - `"Payment successful"`

### D. Admin Rejects or Bank Payout Fails (`REJECTED` / `FAILED`)
- **Transaction History Status Badge (Withdrawal row):** `failed`
- **In-App Notification (`Withdrawal <WDR_ORDER_ID>`):**
  - `"<reason> Full amount ₹<refundedAmount> refunded; no fee charged."`
  - *(Example `<reason>`: admin-entered rejection note 3–255 chars, quick-reject default `"Rejected by admin"`, or payout failure default `"Payment permanently failed"`)*
- **Refund Entry in Transaction History (`Other Income` tab → Type `Refund`):**
  - **Status Badge:** `success`
  - **Note:** `"Full withdrawal refund — no processing fee charged"`
- **Withdrawal Details Timeline Refund Entry:**
  - `"Full requested amount refunded to withdrawable balance"`
