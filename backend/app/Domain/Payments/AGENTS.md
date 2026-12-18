<!-- Parent: ../AGENTS.md -->
<!-- Generated: 2026-10-22 | Updated: 2026-10-22 -->

# Payments

## Purpose
Payment record lifecycle: manual confirm/reject by staff, provider webhooks with replay protection, and reconciliation of the order's `payment_status` from the payment ledger.

## Key Files
| File | Description |
|------|-------------|
| `PaymentService.php` | `confirm()`, `reject()`, `handleWebhook()`, `syncPreorder()`, `reconcile()` |

## For AI Agents

### Working In This Directory
- `confirm(int $paymentId, ?int $actorId, ?string $providerRef = null): Payment` — one `DB::transaction`, `lockForUpdate()` on the payment row.
  - If the payment is already `confirmed` or `refunded`, return it immediately to avoid duplicate entries.
  - Not `pending` → 409 `INVALID_STATE` ("Payment khong o trang thai pending").
  - Duplicate `provider_reference` for the same provider → 409 `INVALID_STATE` ("Trung provider reference").
  - `settle()` locks the order, updates the payment, recalculates the order totals, and calls `syncPreorder()`. Then `confirm()` logs `payment.confirmed`.
- Gotcha: the duplicate-reference check is `Payment::where('provider', $payment->provider)->where('provider_reference', $providerRef)`. `provider` is nullable and `CheckoutService` never sets it, so Eloquent turns it into `provider IS NULL` and a second NULL-provider payment carrying the same reference is rejected — even though the DB index `payments_provider_ref_uidx` is partial (`WHERE provider IS NOT NULL AND provider_reference IS NOT NULL`) and would allow it.
- `reject(int $paymentId, ?int $actorId, string $reason): Payment` — only from `pending`; sets `status='failed'` + `reject_reason`; logs `payment.rejected`. It does not reconcile the order.
- `handleWebhook(string $provider, string $eventId, array $payload): array` — one transaction; dedupes on `(provider, event_id)` via `payment_events` (UNIQUE index). A replay returns `['deduped' => true, 'event_id' => ...]`.
  - Stores a **redacted** payload: only `status` and `amount` are persisted, never the raw body.
  - For a pending payment, check the status and any supplied amount before calling `settle()`. Record `payment.webhook` once per event.
  - Gotcha: the webhook audit entry is `payment.webhook`, not `payment.confirmed` — the inline confirmation inside `handleWebhook()` still writes no `payment.confirmed` row.
- `syncPreorder(Payment $payment): void` — `kind === 'deposit'` → `PreorderService::markDepositPaid($order_id)`; `kind === 'balance'` → `markBalancePaid($order_id)`. Resolved through the container (`app(PreorderService::class)`) rather than constructor injection — that is what keeps Payments and Preorders free of a circular DI dependency. Keep it that way.
- `reconcile(int $orderId): void` locks the order and calls `updateTotals()`. That method subtracts refunds from confirmed payments and stores the net amount in `orders.paid_amount`. Refunds set `payment_status` to `partially_refunded` or `refunded`. Otherwise the amount determines whether the order is `unpaid`, `partially_paid`, or `paid`.
- Two different status vocabularies: the **order** status (`unpaid|partially_paid|paid|...`) and the **payment row** status (`pending|confirmed|failed|refunded`). Do not mix them.
- Domain errors use the repo contract: `abort(response()->json(['error' => ['code' => 'INVALID_STATE', 'message' => '...']], 409))`.

### Testing Requirements
- `make test` from repo root (phpunit, db `wibu_store_test`); `make pint` style gate.
- `Feature/PaymentTest.php` covers confirm/reject and webhook handling.
- In `Feature/PaymentTest.php`, replay a webhook with the same `provider` and `event_id`. Verify that `payment_events.payload_redacted` contains only `status` and `amount`.
- Reconcile changes need assertions on `orders.paid_amount` and `orders.payment_status` for the deposit / balance / refund paths.

### Common Patterns
- `payments.idempotency_key` is UNIQUE; `CheckoutService` writes `pay:o{orderId}:{kind}`, `PreorderService::markBalanceDue` writes `pay:o{orderId}:balance`.
- `payments.amount` has a DB CHECK `amount >= 0`; amounts are integer VND.
- Every mutating method ends with `return $payment->fresh()` so callers get post-update state.
- Admin entry points are `POST /api/v1/admin/payments/{id}/confirm` and `/reject`, both behind `perm:payments.confirm`. Provider webhooks arrive on `POST /api/v1/webhooks/payments/{provider}` (no `perm:` gate).

## Dependencies

### Internal
- `App\Models\Payment`, `PaymentEvent`, `Order`, `ActivityLog`
- `App\Domain\Preorders\PreorderService` (deposit and balance updates), `App\Domain\Common\Statuses` (payment statuses and kinds)
- Callers: `App\Http\Controllers\Api\V1\Admin\AdminOperationsController` (confirm, reject, webhook)

### External
- `laravel/framework` — `DB`
- Postgres — row locks, partial unique index on `(provider, provider_reference)`, unique `idempotency_key`

<!-- MANUAL: -->
