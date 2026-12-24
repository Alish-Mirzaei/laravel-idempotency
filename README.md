# Laravel Idempotency

`Idempotency-Key` middleware for Laravel APIs. When a client retries a request, it gets the first response back and the action does not run twice.

![tests](https://github.com/Alish-Mirzaei/laravel-idempotency/actions/workflows/tests.yml/badge.svg)

## The problem

A customer pays, the network drops, and the app sends the request again. Without protection the customer is charged twice.

## Usage

```php
Route::post('/payments', PaymentController::class)->middleware(['auth:sanctum', 'idempotent']);

// Allow requests that do not send the header:
Route::post('/orders', OrderController::class)->middleware(['auth:sanctum', 'idempotent:optional']);
```

The client sends a unique key, and reuses it only when it retries:

```http
POST /payments
Idempotency-Key: 5f0c1b9e-6a0e-4c0b-9a51-0d6d3c0a7f11
```

| Situation | Response |
| --- | --- |
| First request | Runs normally |
| Retry after it finished | The stored response, with `Idempotent-Replayed: true` |
| Retry while it is still running | `409` with `Retry-After` |
| Same key, different request | `422` |
| Header missing on a required route | `400` |
| First request ended in a server error | The key is released, so a retry runs again |

## Design

- **The database picks the winner.** The key is a primary key, so only one of many simultaneous inserts succeeds. A test runs 20 processes at once to check this.
- **Crashed requests recover.** An unfinished key can be taken over after `lock_seconds`.
- **Late results are ignored.** Each attempt has an owner ID. If a slow request was replaced, it cannot overwrite the newer result.
- **Keys belong to one user.** Another user sending the same key never sees your response.

## Limits

- Put `idempotent` after your authentication middleware. Guests are separated only by IP address.
- Responses below 500 are stored, including validation errors. Send a new key after fixing the input.
- If your code calls a payment provider and then crashes, a retry calls the provider again. Pass the same key to the provider as well.
- Streamed responses are not stored.
- Response bodies are stored as plain text in your database until they expire. Schedule `php artisan idempotency:prune` daily.
- The tests run on MariaDB 10.11.

## Install

The package is not on Packagist yet. Add the repository to your `composer.json`:

```json
"repositories": [{"type": "vcs", "url": "https://github.com/Alish-Mirzaei/laravel-idempotency"}]
```

```bash
composer require alish-mirzaei/laravel-idempotency:dev-main
php artisan migrate
php artisan vendor:publish --tag=idempotency-config   # optional
```

## Tests

```bash
docker run -d --rm -p 3306:3306 -e MARIADB_ROOT_PASSWORD=secret -e MARIADB_DATABASE=testing mariadb:10.11
composer test
composer analyse
```

## License

MIT
