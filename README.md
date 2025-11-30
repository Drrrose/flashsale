# Laravel Flash-Sale API

A high-concurrency API for flash sales that handles inventory correctness, short-lived holds, and idempotent payment webhooks.

## Tech Stack

-   **Laravel 12**
-   **MySQL (InnoDB)** - For ACID compliance and row-level locking
-   **Laravel Cache** - For optimized stock queries

## Architecture Principles

### 1. **Stock is the Source of Truth**

The `products.stock` column is the single source of truth. All operations use atomic database updates to prevent race conditions and overselling.

### 2. **Hold-Before-Order Pattern**

Instead of creating orders directly, we:

1. Create a temporary "hold" that reserves stock for 2 minutes
2. Convert the hold to an order only after user confirmation
3. Expire unused holds automatically to release inventory

### 3. **Idempotent Webhooks**

Payment webhooks use the "Trust but Verify" approach:

-   Each webhook stores its `Idempotency-Key` in the database
-   Duplicate requests return the same response without re-processing
-   Out-of-order webhooks are handled gracefully

### 4. **Atomic Operations**

All stock modifications use one of these approaches:

-   Raw SQL with conditional updates: `UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?`
-   `lockForUpdate()` within database transactions
-   Both prevent overselling even under high concurrency

## Installation

### Prerequisites

-   PHP 8.2+
-   MySQL 5.7+ / MariaDB 10.3+
-   Composer

### Setup

```bash
# Clone and install dependencies
git clone <repository>
cd flashsale
composer install

# Configure environment
cp .env.example .env
php artisan key:generate

# Update .env with your database credentials:
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=flashsale
DB_USERNAME=root
DB_PASSWORD=your_password

# Run migrations and seed test data
php artisan migrate --seed

# Start the application
php artisan serve
```

The API will be available at `http://localhost:8000`

### Running the Scheduler (for Hold Expiry)

The system includes a background job that expires abandoned holds every minute:

```bash
# In a separate terminal
php artisan schedule:work
```

Or add to your crontab:

```bash
* * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
```

## API Endpoints

### 1. Get Product Details

```http
GET /api/products/{id}
```

Returns current stock level (cached for performance).

**Response:**

```json
{
    "stock": 100
}
```

### 2. Create Hold

```http
POST /api/holds
Content-Type: application/json

{
  "product_id": 1,
  "qty": 2
}
```

Creates a 2-minute hold on inventory.

**Success Response (201):**

```json
{
    "hold_id": "uuid-here",
    "expires_at": "2024-01-01T12:02:00.000000Z",
    "token": "random-token"
}
```

**Sold Out Response (409):**

```json
{
    "message": "Sold Out"
}
```

### 3. Create Order

```http
POST /api/orders
Content-Type: application/json

{
  "hold_id": "uuid-from-previous-step"
}
```

Converts a valid hold into a pending order.

**Success Response (201):**

```json
{
    "order_id": 123,
    "status": "pending_payment"
}
```

**Error Responses:**

-   `400` - Hold expired or not active
-   `404` - Hold not found

### 4. Payment Webhook

```http
POST /api/payments/webhook
Idempotency-Key: unique-webhook-id
Content-Type: application/json

{
  "order_id": 123,
  "status": "success"
}
```

Processes payment confirmation idempotently.

**Success Response (200):**

```json
{
    "message": "Processed"
}
```

## Testing

### Run All Tests

```bash
php artisan test
```

### Run Flash Sale Tests Specifically

```bash
php artisan test tests/Feature/FlashSaleTest.php
```

### Test Coverage Includes:

1. **Inventory Boundary Test** - Verifies stock never drops below zero even with concurrent requests
2. **Expiry Test** - Confirms expired holds release stock back to inventory
3. **Idempotency Test** - Ensures duplicate webhooks don't double-process orders

## Key Invariants

### Database Invariants

-   ✅ Stock can never be negative
-   ✅ Stock + Active Holds = Original Inventory
-   ✅ Each order maps to at most one hold
-   ✅ Webhook processing is idempotent

### Business Rules

-   Holds expire after 2 minutes if not converted to orders
-   Payment failures automatically release stock
-   Concurrent requests for the same product are safely serialized
-   Cache is invalidated immediately on stock changes

## Logging & Monitoring

The system logs critical events:

-   **Stock Contention**: When users fail to get holds due to insufficient inventory
-   **Webhook Retries**: When duplicate idempotency keys are detected
-   **Deadlocks**: Database deadlock errors for troubleshooting

Check logs at `storage/logs/laravel.log`

## Production Considerations

### Performance Optimization

-   **Database Indexing**: Ensure indexes on `expires_at`, `idempotency_key`, and foreign keys
-   **Cache Driver**: Use Redis instead of database cache for better performance
-   **Connection Pooling**: Configure MySQL max_connections based on expected load

### Scaling

-   Consider read replicas for product stock queries
-   Use queue workers for webhook processing in high-volume scenarios
-   Monitor slow query log for optimization opportunities

### Security

-   Add API authentication (Laravel Sanctum already installed)
-   Validate webhook signatures from payment providers
-   Rate limit critical endpoints

## License

Open-source software licensed under the MIT license.
