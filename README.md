# WordPress Multisite SaaS starter

A visitor picks a plan, pays with **Stripe Checkout in test mode**, and a webhook provisions a subsite on the network: new site, Local Service theme, admin user, welcome email. A failed payment or cancellation archives the site. A renewal or reactivation brings it back.

The network plugin is `saas-provisioner`. The pricing page is the `[saas_pricing]` shortcode. New sites use the `local-service` block theme (one template).

```mermaid
sequenceDiagram
  actor Visitor
  participant Site as Network site
  participant Stripe
  participant Hook as Webhook
  participant WP as Multisite

  Visitor->>Site: Choose a plan
  Site->>Stripe: Create a test Checkout Session
  Visitor->>Stripe: Pay with a test card
  Stripe->>Hook: checkout.session.completed
  Hook->>Hook: Verify signature, claim event id
  Hook->>WP: Create subsite, user, and theme
  WP->>Visitor: Welcome email
  Stripe->>Hook: invoice.payment_failed or subscription.deleted
  Hook->>WP: Archive the subsite
  Stripe->>Hook: invoice.paid or subscription active
  Hook->>WP: Restore the subsite
```

## Quick start

Requires Docker.

```bash
cp .env.example .env
./bin/setup.sh
```

Then:

1. Open [http://localhost:8080](http://localhost:8080). Network admin is `/wp-admin/` (user and password are in `.env`). Mail is [http://localhost:8025](http://localhost:8025).
2. In the [Stripe test dashboard](https://dashboard.stripe.com/test/apikeys), copy a secret key (`sk_test_…` or `rk_test_…`) into `.env` or **Network Admin → Tenants**.
3. Create a recurring Price and paste its `price_…` id into a plan on that screen.
4. Forward webhooks:

```bash
docker compose --profile stripe up stripe
```

Copy the `whsec_…` signing secret into `.env` as `STRIPE_WEBHOOK_SECRET`, or paste it on the Tenants screen. If you change `.env`, recreate WordPress: `docker compose up -d --force-recreate wordpress`.

5. Submit the pricing form. Test card `4242 4242 4242 4242`, any future date, any CVC.

The webhook URL is `http://localhost:8080/wp-json/saas/v1/stripe` (also shown on the Tenants screen). A new site shows up at `http://localhost:8080/{slug}/` and in the tenant list.

## How it works

Checkout posts to `admin-post.php`, which creates a Stripe subscription session and sends the plan id, site title, and customer name as metadata. The REST endpoint reads the raw body, checks `Stripe-Signature` (HMAC-SHA256, five-minute tolerance), and claims the event id in `wp_saas_events` so a retry cannot create a second site. A failed handler releases the claim and returns 500 so Stripe can try again.

| Stripe event | Result |
| --- | --- |
| `checkout.session.completed` (subscription, paid) | Create the subsite, user, and welcome email |
| `invoice.payment_failed`, subscription `past_due` or `unpaid` | Archive the site |
| `customer.subscription.deleted` (or `canceled`) | Archive the site and mark it canceled |
| `invoice.paid` | Restore a suspended site. A canceled site stays archived |
| subscription `active` or `trialing` | Restore the site |

Tenants are stored in `wp_saas_tenants` (the network prefix may differ). The homepage of a new site is seeded from `local-service/patterns/home.php`.

## Security

- The webhook is public because Stripe cannot send a WordPress nonce. Nothing runs until the signature matches. Compared with `hash_equals`.
- Event ids are inserted with `INSERT IGNORE`, so retries are idempotent. Checkout and the Tenants screen use nonces. The Tenants screen requires `manage_network`.
- Output is escaped, SQL is prepared, and table names are limited to the two plugin tables.
- Only `sk_test_` / `rk_test_` secret keys and `whsec_` signing secrets are stored. Live keys are rejected. Environment variables override saved keys and are not written back into the database.
- Checkout redirects only to `https://checkout.stripe.com`.

## Tests

```bash
composer install
composer lint
composer test
```

PHPUnit covers signature checks, idempotency, the billing signals, slug assignment, and plan normalization. WordPress itself is not booted. GitHub Actions runs the same lint and tests.

## About the author

Demetrius Moreland ([@cocodreamz87](https://github.com/cocodreamz87)). Contact: [example.com/contact](https://example.com/contact).
