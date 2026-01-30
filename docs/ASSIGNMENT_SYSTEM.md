## Bulk Order Assignment System — Design + APIs + Logic (PHP + MySQL)

### 1) Database design

#### Tables (core)
- **`orders`**
  - **PK**: `order_id`
  - **Columns**: `order_date`, `delivery_location`, `order_value`, `status (NEW|ASSIGNED|UNASSIGNED)`, audit timestamps
- **`couriers`**
  - **PK**: `id`
  - **Columns**: `name`, `daily_capacity`, `current_assigned_count`, `is_active`, audit timestamps
- **`courier_locations`** (normalization of `serviceable_locations`)
  - **PK**: `(courier_id, location)`
  - **FK**: `courier_id -> couriers.id`
- **`assignment_runs`** (bulk job audit)
  - **PK**: `run_id`
  - Stores who requested, when, filters, counts, status
- **`order_assignments`**
  - **PK**: `assignment_id`
  - **FKs**: `run_id -> assignment_runs.run_id`, `order_id -> orders.order_id`, `courier_id -> couriers.id`
  - **Uniq**: `order_id` (prevents duplicate assignment)
- **`assignment_failures`**
  - Captures per-order failures during a run (partial assignment supported)

#### Indexes (performance)
Chosen to accelerate the highest-frequency queries and keep locking scoped:
- **`orders(status, delivery_location, order_date, order_id)`**
  - **Why**: fetching unassigned/new orders usually filters by `status` and optionally `delivery_location`. `order_date, order_id` supports stable pagination.
- **`orders(status, order_date, order_id)`**
  - **Why**: common fallback when no location filter is given.
- **`courier_locations(location, courier_id)`**
  - **Why**: quickly find couriers serviceable for a given location.
- **`couriers(is_active, daily_capacity, current_assigned_count)`**
  - **Why**: quickly filter to couriers with remaining capacity and lock only those rows.
- **`order_assignments`**: `UNIQUE(order_id)`, plus run/courier indexes
  - **Why**: enforce “one order assigned once” and enable run results queries.

### 2) Bulk assignment logic

#### Goal
Assign a batch of `NEW/UNASSIGNED` orders to couriers that:
- cover the order’s `delivery_location`
- have remaining capacity: `daily_capacity - current_assigned_count > 0`

#### Algorithm (high level)
1) Start a DB transaction.
2) Create an `assignment_runs` row (status `RUNNING`).
3) Select candidate orders with row locks to avoid double processing:
   - `SELECT ... FROM orders WHERE status IN ('NEW','UNASSIGNED') ... FOR UPDATE SKIP LOCKED LIMIT N`
4) For those orders’ locations, select eligible couriers and lock their rows:
   - join `courier_locations` + `couriers`
   - lock courier rows via `FOR UPDATE` (or lock `couriers` by ids)
5) In memory, assign orders using a deterministic strategy (simple + fair):
   - Group orders by location.
   - For each location, use a **min-heap / round-robin** over couriers with remaining capacity to spread load.
6) Persist assignments:
   - Insert into `order_assignments` (unique `order_id` prevents duplicates).
   - Update `orders.status='ASSIGNED'`.
   - Update `couriers.current_assigned_count = current_assigned_count + k` for each courier.
7) For unassigned orders in the batch, write `assignment_failures` rows and set order `status='UNASSIGNED'`.
8) Mark run `COMPLETED` with summary counts and commit.

#### Assignment failures & errors
- **Internal errors** (DB deadlocks/timeouts): rollback transaction, mark run `FAILED`, return error with `run_id`.
- **3rd party errors** (if you later call an external routing/pricing service):
  - Use **timeouts + retries** (exponential backoff).
  - Treat failures as per-order (record in `assignment_failures`) so the bulk run can still partially succeed.

### 3) REST API design

#### 1) Fetch unassigned orders
- **Method**: `GET`
- **Endpoint**: `/orders/unassigned`
- **Query params**:
  - `limit` (default 100, max 1000)
  - `cursor` (default 0) — last seen `order_id` for keyset-style pagination
  - `location` (optional)
- **Response**
  - `data`: list of orders
  - `next_cursor`: `order_id` of last item (or null)

#### 2) Fetch available couriers
- **Method**: `GET`
- **Endpoint**: `/couriers/available`
- **Query params**:
  - `location` (optional)
  - `limit` (default 100, max 1000)
  - `cursor` (default 0) — last seen courier `id`
- **Response**
  - `data`: list of couriers with `remaining_capacity`
  - `next_cursor`

#### 3) Bulk assigning orders
- **Method**: `POST`
- **Endpoint**: `/assignments/bulk`
- **Request JSON**
  - `limit`: number of orders to attempt in this run
  - `location` (optional): restrict to a location
  - `requested_by` (optional): username/email
- **Response JSON**
  - `run_id`
  - `status`
  - `assigned_count`
  - `unassigned_count`
  - `errors` (optional)

#### 4) Viewing assignment results
- **Method**: `GET`
- **Endpoint**: `/assignments/{run_id}`
- **Response JSON**
  - run metadata + `assignments` list + `failures` list

### 4) Performance & scalability (1000–10000 orders/day)
- **Bulk optimization**
  - Assign in batches (e.g., 200–1000 orders per run).
  - Use set-based inserts/updates; avoid per-row round trips.
- **Avoid race conditions**
  - Lock orders being processed: `FOR UPDATE SKIP LOCKED`.
  - Lock couriers being updated: `FOR UPDATE` on courier rows.
  - Enforce uniqueness with `UNIQUE(order_id)` in `order_assignments`.
- **Transactions/locks**
  - One transaction per run ensures courier counts and assignments stay consistent.
  - If deadlock happens, retry the whole run.
- **Pagination/batching**
  - `GET /orders/unassigned` uses keyset cursor (`order_id`) for stable paging.
  - Bulk run uses `LIMIT` and can be called repeatedly by a scheduler.
- **Other scenarios**
  - Daily reset of `current_assigned_count` (cron job) or make counts per day (separate table) if you need historical accuracy.

### 5) Edge cases
- **No available couriers**: create run, mark each order with `NO_COURIER`, set orders to `UNASSIGNED`.
- **Partial assignment**: assigned orders commit; unassigned orders recorded in `assignment_failures`.
- **Courier capacity updates during run**: courier rows are locked; other transactions will wait, preventing over-assignment.
- **Duplicate assignment prevention**: unique constraint on `order_assignments.order_id` + order row locks.

### 6) Error cases
- **Retry logic**
  - Retry on transient DB errors (deadlock/lock wait timeout) with backoff.
  - Retry external calls per-order with max attempts; record final failure.
- **Logging/monitoring**
  - Log every run and failure.
  - Metrics: assigned/unassigned counts, runtime, retry counts, deadlocks.
- **Real-time improvements**
  - Add a job queue (RabbitMQ/SQS) for event-driven assignment.
  - Add outbox table for reliable integration events to other systems.

