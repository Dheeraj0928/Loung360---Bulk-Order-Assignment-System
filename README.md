# Loung360 — Bulk Order Assignment System (PHP + MySQL)

Backend service for bulk assigning thousands of daily orders to couriers with **capacity, location matching, race-condition safety**, and **auditable assignment runs**.

## Tech
- PHP 8+ (plain PHP, no framework)
- MySQL 8+

## Quick start
### Prerequisites (on your PC)
- Install **PHP 8+** and make sure `php` is available in PATH
- Install **MySQL 8+**

1) Create DB and tables
- Run `db/schema.sql` in MySQL.
- (Optional) Run `db/seed.sql` for sample data.

2) Configure environment
- Copy `config/config.example.php` to `config/config.php` and edit DB creds.

3) Start the API

```bash
php -S 127.0.0.1:8080 -t public
```

4) Verify
- Health: `GET http://127.0.0.1:8080/health`

## API summary
- `GET /orders/unassigned?limit=100&cursor=0&location=...`
- `GET /couriers/available?location=...&limit=100&cursor=0`
- `POST /assignments/bulk`
- `GET /assignments/{run_id}`

## Curl examples

```bash
curl "http://127.0.0.1:8080/orders/unassigned?limit=100&cursor=0"
curl "http://127.0.0.1:8080/couriers/available?location=CITYZONE_A&limit=100&cursor=0"
curl -X POST "http://127.0.0.1:8080/assignments/bulk" ^
  -H "Content-Type: application/json" ^
  -d "{\"limit\":500,\"location\":\"CITYZONE_A\",\"requested_by\":\"ops@company.com\"}"
curl "http://127.0.0.1:8080/assignments/1"
```

See `docs/ASSIGNMENT_SYSTEM.md` for full schema, indexes, algorithm, payloads, and edge cases.

