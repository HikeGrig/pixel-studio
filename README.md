# Pixel Studio: image generation on Pixelforge

Laravel 12 + Vue 3 + Inertia app for the PromptEdit take-home. Users sign in, buy (fake) credits, generate images
through [Pixelforge](https://pixelforge.promptedit.dev/docs), and pay Pixelforge's cost + 25%.

## Run it

```bash
composer install && npm install && npm run build
cp .env.example .env && php artisan key:generate
# set PIXELFORGE_API_KEY, PIXELFORGE_WEBHOOK_SECRET, ADMIN_EMAILS
php artisan migrate
php artisan serve            # web
php artisan queue:work       # submits generations to Pixelforge
php artisan schedule:work    # polls generations whose webhooks are late (every minute)
```

Webhook URL to set in the Pixelforge dashboard: `https://<your-host>/webhooks/pixelforge`.

Tests: `vendor/bin/pest` (pricing math against the docs' own examples, webhook dedupe/order, retries).

## How money works

**Unit.** Every amount is an integer number of *nanodollars* (1 USD = 10⁹). Pixelforge reports costs with exactly
9 decimals, so nanodollars hold every provider cost exactly. Arithmetic is integer or bcmath, never float
(`app/Support/Money.php`, `app/Services/Pixelforge/Pricing.php`).

**Provider cost** = Σ tokens × rate / 1M, using the `rates` stored on the generation (Pixelforge fixes them at
creation, so a later price change can't change an old generation's cost).

**User price** = provider cost × 1.25, **rounded up to the next whole nanodollar**. The markup can create a
fraction of a nanodollar (e.g. 1 × 1.25); rounding up means we never undercharge, and the rounding is at most
$0.000000001 per image. The UI shows 4 decimals rounded up; hovering shows the exact amount.

**Before submitting** we show two numbers, computed on the server by the same code:
- *typical*: estimated text tokens (`ceil(chars/4)`, Unicode characters) and the middle of the reasoning range;
- *at most*: text +15 % and the maximum reasoning tokens for that quality (matches the docs' worked example, $0.373875).

**Balance (stretch).** Credits are an append-only ledger (`credit_transactions`); balance = SUM(amount).
On submit we **hold the maximum price**, so a balance can never go negative however the real cost turns out.
When the image succeeds we release the hold and charge the real price; when it fails we only release the hold
(failed images are free). Each of hold/release/charge is unique per generation in the database, so no retry or
duplicate webhook can apply it twice. Submitting locks the user row, so two fast clicks can't spend the same credits.

## How Pixelforge's misbehaviour is handled

| Pixelforge does | We do |
|---|---|
| 503 overloaded / 429 rate or concurrency limit | The submit runs in a queued job; it waits `Retry-After` (and backs off 2, 4, 8… s, max 60 s) up to 8 tries, then fails the generation *free*. |
| Timeout / network error on create | Same retry. Every attempt sends the same `Idempotency-Key` (our generation's UUID), so a retry can never create or bill a second image. |
| 400 content policy, 429 daily limit | Final: generation shown as failed with a clear message, hold released. |
| Webhook delivered twice | `webhook_events.event_id` is unique; the event is stored and applied in **one transaction**, so a duplicate is a no-op, and if applying fails nothing is stored and Pixelforge retries. |
| Same outcome under a different event id (resend) | Money is only written when a generation *first* becomes final, under a row lock. |
| Events out of order | Status only moves forward (`submitting → queued → processing → succeeded/failed`); never back from a final state. |
| Webhook arrives before our POST returned | We create our row *before* calling Pixelforge and send its UUID in `metadata.local_id`; webhooks are matched by provider id or that UUID. |
| Webhook never arrives | `pixelforge:sync` (every minute) polls generations with no news for 60 s; it also re-dispatches submits stuck after a worker crash (same idempotency key). |
| Forged / replayed webhook | HMAC-SHA256 of `t.body` with the key's secret, compared in constant time; timestamps older than 5 minutes are rejected. |

All state changes go through one class, `GenerationSync::apply()`, used by webhooks, the submit job and polling.

## Admin report (stretch)

`/admin/report` (users in `ADMIN_EMAILS`): per UTC day and per user, what users were charged, what Pixelforge
charged us, and profit. Days are the day a generation *completed*, which is how Pixelforge bills. Each day's provider
cost is compared with `GET /v1/usage` for this key and marked ✓/✗.

## Decisions I made where the brief was open

- **Image storage:** not copied; after 24 h the card says the link expired (the brief allows this).
- **Estimate vs hold:** the hold is the true maximum, not the typical estimate, so a user can't overspend.
- **Rounding:** up, per generation (above). Reports show exact 9-decimal amounts, no rounding.
- **Live status:** the page reloads only the data every 2.5 s while something is pending (no websocket server needed).
- **Webhook work inline:** applying an event is a few row updates inside one transaction, well under Pixelforge's
  10 s limit, so it runs in the request; slow work (calling Pixelforge) is always in the queue.
