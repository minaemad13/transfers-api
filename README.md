# Station Transfer Reconciliation API

This repository contains a backend service designed to ingest station transfer events safely from an external system and expose a reconciliation summary per station.

## 🚀 Tech Stack & Requirements

* **Language & Framework:** PHP 8.3.12 / Laravel 12.53.0 
* **Database:** SQLite (A lightweight relational database, chosen to satisfy the swappable store requirement while keeping the setup simple) 
* **Infrastructure:** Docker, Docker Compose, Nginx 
* **Testing:** PHPUnit 

---

## 🏗️ Design Notes: Strategy & Tradeoffs

As requested in the assignment deliverables, here are the architectural decisions made to handle concurrency, idempotency, and data validation

### 1. Concurrency Strategy
* **Approach:** The system relies on a database-level unique constraint on the `event_id` column combined with atomic database operations 
* **Tradeoffs & Justification:** Offloading the concurrency control to the database's native locking mechanism ensures robust data integrity without requiring complex, in-memory distributed locks (like Redis). While it tightly couples the concurrency safety to the database layer, it allows the application containers to scale horizontally effortlessly and safely prevents double-insertions during overlapping requests

### 2. Idempotency Strategy
* **Approach:** The `POST /transfers` endpoint is strictly idempotent by `event_id`
* **Behavior:** If an event with the same `event_id` already exists, the application safely skips the insertionskipped records and returns this in the `duplicates` count

### 3. Validation Strategy ("Fail-Fast")
* **Decision:** A strict "fail-fast" validation strategy was chosen over partial acceptance
* **Behavior:** If the batch payload shape is invalid (e.g., negative amounts, missing fields, or invalid ISO8601 dates), the entire batch is rejected with an HTTP `422 Unprocessable Entity` (Laravel's standard for `400 Bad Request` validation failures) 

### 4. Summary Calculation Decisions
* **Decision:** The `events_count` returned in the summary endpoint reflects the count of **all** stored events for that station, regardless of their status
* **Behavior:** However, the `total_approved_amount` strictly sums only the events where `status == "approved"`the database but are treated as zero during the financial aggregation

---

## ⚙️ Running the Application

This project includes a `Makefile` to fulfill the required running contracts.

### Option A: Running with Docker (Required)
Ensure Docker Desktop or Docker Engine is installed and running.

1. **Start the environment (Builds and runs in background):**
   ```bash
   make docker-run
(Under the hood, this runs: docker compose up --build -d and migrates the database) Run the test suite:Bashmake docker-test
(Under the hood, this runs tests inside the container: docker compose exec app php artisan test) Option B: Running LocallyRequires PHP 8.2+, Composer, and the SQLite extension installed locally.Install dependencies and setup the database:Bashmake setup
Start the local development server:Bashmake run
(Under the hood, this runs: php artisan serve) Run the test suite:Bashmake test
(Under the hood, this runs: php artisan test) 🧪 Testing RequirementsThe application includes a comprehensive PHPUnit test suite consisting of 15 automated tests.The tests are strictly mapped to the assignment requirements:Batch insert returns correct inserted/duplicates counts.Duplicate events do not change totals.Out-of-order chronological arrivals still produce the same totals.Concurrent ingestion of identical IDs does not double-count.Summary endpoint correctness and isolation per station.Validation failure behavior (Fail-fast strategy verification).
## 📡 API Examples (cURL)

By default, the application runs on `http://localhost:8000`.

### 1. Ingest Events

**Endpoint:** `POST /api/transfers`
**Description:** Ingests a batch of transfer events into the system.

**Request Example:**
```bash
curl -X POST http://localhost:8000/api/transfers \
-H "Content-Type: application/json" \
-H "Accept: application/json" \
-d '{
    "events": [
        {
            "event_id": "evt_12345",
            "station_id": "S1",
            "amount": 100.50,
            "status": "approved",
            "created_at": "2026-02-19T10:00:00Z"
        },
        {
            "event_id": "evt_12346",
            "station_id": "S1",
            "amount": 50.00,
            "status": "declined",
            "created_at": "2026-02-19T10:05:00Z"
        }
    ]
}'
```

**Expected Response (200 OK):**
```json
{
    "inserted": 2,
    "duplicates": 0
}
```

---

### 2. Get Station Summary

**Endpoint:** `GET /api/stations/{station_id}/summary`
**Description:** Retrieves a summary of events and total approved amounts for a specific station.

**Request Example:**
```bash
curl -X GET http://localhost:8000/api/stations/S1/summary \
-H "Accept: application/json"
```

**Expected Response (200 OK):**
```json
{
    "station_id": "S1",
    "total_approved_amount": 100.50,
    "events_count": 2
}
```