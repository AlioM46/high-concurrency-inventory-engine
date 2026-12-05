# StockForge: Project Task Tracker & Execution Roadmap

**Status Legend:**
- 🔴 `[TODO]` Pending
- 🟡 `[IN PROGRESS]` Implementation underway or awaiting verification
- 🟢 `[DONE]` Completed and verified

---

## Phase 1: Architecture, ERD & System Blueprint
- [x] **Task 1.1:** Define project vision, requirements, and invariants document (`README.md`). 🟢
- [x] **Task 1.2:** Design complete Entity-Relationship Diagram (ERD) with relational constraints. 🟢
- [x] **Task 1.3:** Map Finite State Machines (FSM) for Reservations and Orders. 🟢
- [x] **Task 1.4:** Define RESTful API endpoints and Idempotency specifications. 🟢
- [x] **Task 1.5:** Review and finalize data modeling and audit all columns with user. 🟢

---

## Phase 2: Environment Setup & Infrastructure
- [x] **Task 2.1:** Create and verify `docker-compose.yml` (PostgreSQL 16 + Redis 7 + health checks). 🟢
- [x] **Task 2.2:** Initialize Laravel 12 API backend with PHP 8.4 and strict typing. 🟢
- [x] **Task 2.3:** Configure PostgreSQL and Redis connections inside Laravel `.env`. 🟢
- [x] **Task 2.4:** Build and test initial database migrations with all Foreign Keys & Check Constraints. 🟢
- [x] **Task 2.5:** Create API health check endpoint (`/api/v1/health`) verifying DB and Redis ping. 🟢

---

## Phase 3: The Concurrency Reservation Engine (Core) - [100% COMPLETED 🟢]
- [x] **Task 3.1:** Implement Standard API Architecture (`ApiResponse` Trait) & Core Read APIs (Products, Warehouses, Inventory). 🟢
- [x] **Task 3.2:** Implement Double-Entry `StockMovement` ledger service (`StockMovementService`) with row-level pessimistic locking (`lockForUpdate`). 🟢
- [x] **Task 3.3:** Build Stock Inward/Adjustment API with ledger tracking (`POST /api/v1/inventory/adjustments`). 🟢
- [x] **Task 3.4:** Implement Concurrency Strategy A: Pessimistic Locking (`lockForUpdate` with deterministic sorted ID locks). 🟢
- [x] **Task 3.5:** Implement Concurrency Strategy B: Atomic Conditional Update (`UPDATE ... WHERE available >= qty`). 🟢
- [x] **Task 3.6:** Implement `IdempotencyMiddleware` supporting `Idempotency-Key` and request payload hashing. 🟢
- [x] **Task 3.7:** Implement Reservation Expiry Queue Job (Redis delayed dispatch for 10-minute TTL). 🟢
- [x] **Task 3.8:** Write Pest/PHPUnit unit & integration tests for single-unit and multi-unit reservation claims under concurrency. 🟢

---

## Phase 4: Order Lifecycle & Payment Webhooks
- [x] **Task 4.1:** Implement Order creation service bound to active reservations. 🟢
- [x] **Task 4.2:** Build Stripe integration service (PaymentIntent creation in test mode). 🟢
- [x] **Task 4.3:** Build Stripe Webhook receiver with signature validation. 🟢
- [x] **Task 4.4:** Implement Webhook deduplication using `payment_webhook_events` table. 🟢
- [x] **Task 4.5:** Implement Expiry vs. Payment Race Condition guard (Atomic Compare-and-Swap). 🟢
- [x] **Task 4.6:** Implement automated refund trigger if payment succeeds on an already expired reservation. 🟢

---

## Phase 5: Reconciliation & Observability
- [x] **Task 5.1:** Build read-only `inventory:reconcile` command with optional organization scope and table/JSON output; return a failing exit code when discrepancies exist. 🟡
- [x] **Task 5.2:** Add JSON log formatting and request, tenant, and order correlation context to API requests and order creation. 🟡
- [x] **Task 5.3:** Create paginated reconciliation report endpoint (`GET /api/v1/reconciliation/report`) with optional organization scope. 🟡
## Task 5.4: Optimize Reconciliation Memory Usage

**Priority:** High
**Status:** Pending

### Objective
Optimize the inventory reconciliation process to avoid loading all discrepancy records into application memory at once.

### Current Problem
The current `discrepancies()` method uses Laravel's `get()` method:

```php
return $this->discrepancyQuery($organizationId)
    ->get()
    ->map(fn (object $row): array => $this->formatDiscrepancy($row));
```

`get()` loads all matching discrepancy records into memory.

If the system detects hundreds of thousands of discrepancies, this can cause excessive memory consumption or a PHP memory limit error.

### Tasks

- [ ] Review the current memory usage of `InventoryReconciliationService`.
- [ ] Implement batch processing using Laravel `chunk()` or an appropriate alternative.
- [ ] Update the Artisan command to process discrepancies in batches instead of loading all results into a Collection.
- [ ] Maintain an accurate total discrepancy count without storing all discrepancy records in memory.
- [ ] Preserve the existing reconciliation calculations and output behavior where practical.
- [ ] Verify that batch processing does not skip or duplicate records.
- [ ] Test with a large dataset to verify reduced memory consumption.
- [ ] Keep API pagination (`paginate()`) separate from Artisan batch processing.

### Acceptance Criteria

- The Artisan command must not load all discrepancies into memory at once.
- Discrepancies must be processed in configurable or appropriately sized batches.
- The total number of discrepancies must remain accurate.
- No records should be skipped or processed more than once.
- Existing API pagination must continue working.
- Memory usage should remain reasonably stable as the dataset grows.

### Important Notes

- `get()` loads all matching results into memory.
- `paginate()` divides results into pages for API consumers.
- `chunk()` processes results in batches for server-side operations.
- Database query performance must also be monitored; reducing PHP memory usage does not automatically reduce database workload.

### Expected Outcome

A scalable reconciliation process capable of handling large inventory datasets without excessive PHP memory consumption.
**Implemented behavior:** The CLI supports `--organization=<UUID>` and `--format=table|json`, never changes inventory, and exits nonzero when discrepancies are found. The report endpoint supports `organization_id` and `per_page` filters; API requests receive an `X-Request-ID` response header and JSON log context.

**Verification note:** Focused automated tests are in place, but cannot currently run because the local PHP CLI is 8.4.0 and the installed Composer dependencies require PHP 8.4.1 or later. Docker is installed but its daemon is unavailable.

---

## Phase 6: Operational Dashboard & Flash Sale Simulator (Next.js)
- [ ] **Task 6.1:** Bootstrap Next.js 15 (App Router) + TypeScript + Tailwind CSS project in `frontend/`. 🔴
- [ ] **Task 6.2:** Build live Inventory & Order status overview dashboard. 🔴
- [ ] **Task 6.3:** Build Flash Sale Simulator UI (virtual users, stock count, concurrency trigger). 🔴
- [ ] **Task 6.4:** Render real-time latency graphs, success/failure counters, and oversell alerts. 🔴

---

## Phase 7: Load Testing, Benchmarking & Portfolio Artifacts
- [ ] **Task 7.1:** Write k6 load test script simulating 500 concurrent users fighting for 20 units. 🔴
- [ ] **Task 7.2:** Benchmark Strategy A (Pessimistic) vs Strategy B (Atomic Update) under load. 🔴
- [ ] **Task 7.3:** Generate benchmark report (RPS, p95, p99 latency, 0-oversold verification). 🔴
- [ ] **Task 7.4:** Finalize GitHub README documentation and architecture walkthrough. 🔴
