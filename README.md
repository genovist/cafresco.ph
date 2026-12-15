# Cafresco ordering web app

Mobile-first ordering app for Cafresco: customers order pickup or takeout, pay with GCash, and earn loyalty points. Partner riders from local rider companies receive jobs, and staff run everything from a POS-style back office.

It runs on **Hostinger shared hosting** (PHP 8 + MySQL), with no build step, no Node and no paid services.

## What's inside

| Area | URL | Who |
| --- | --- | --- |
| Customer app (installable PWA) | `/` | Customers |
| Back office | `/admin/` | Owner and staff |
| Rider partner portal | `/rider/` | Riders |
| Palihog Riders (book a rider for any errand) | `/palihog-riders/` | Anyone with an account |
| One-time installer | `/setup.html` | Owner, once |
| Family gift exchange | `/wishlist/` | Family (shared password) |
| Gift exchange organizer | `/wishlist-org/` | Organizer only |

**Customers:** register with email and mobile, verify their email (and mobile by SMS OTP when an SMS provider is set up), browse the menu (variants and add-ons), check out with pickup, own rider, or a Cafresco partner rider, then pay by GCash by uploading the receipt screenshot and reference number. They can track the order live and earn and redeem points (online orders only). On phones they're offered an "Install app" prompt (Android) or Add to Home Screen instructions (iPhone).

**Back office:** live order board with sound and alerts, payment proof review (duplicate GCash reference warning), order status flow, products with variants, add-on groups, categories, discounts (codes or automatic), customers (block, verify, adjust points, notes), rider companies and rider approvals, reports, settings, staff accounts, and an optional Loyverse import.

**Riders:** register under their rider company, wait for approval, go online, get alerts for "find a rider" orders, accept (first come, first served), then mark picked up and delivered. The customer sees the rider's name, company, plate and number.

**Palihog Riders (off until turned on in Settings → Palihog Riders; the page shows "Coming soon" meanwhile):** anyone can book Cafresco's partner riders for a *padala* (pick up and deliver) or *pabili* (buy and deliver). Both addresses and map pins are required. Customers see the online riders grouped by rider company and can choose one (that rider gets the booking first for 10 minutes, then all riders are asked), or let any online rider send a rate. The customer accepts or declines a rate, then sees the rider live on the map while the trip runs. The customer pays the rider directly (rider's GCash QR with the amount filled in, or cash), before the trip, at pickup or on drop-off. A trip completes when the rider enters the customer's 4-digit drop-off code, the customer taps Received, or 12 hours pass without a complaint.

**Palihog daily rider bill (off by default):** Palihog is free for riders until the owner sets a fee per completed delivery in Settings. With a fee, each day closes at midnight into a bill, due by 12 noon the next day. Riders pay it to Cafresco's GCash QR and upload the receipt; staff approve or reject it in Back office → Palihog Riders. An overdue bill pauses the rider (no new rates on Palihog or Cafresco jobs) until they upload a receipt. Reused screenshots and reference numbers are refused.

**Maps:** without setup, maps use free OpenStreetMap tiles (Leaflet is bundled in `assets/js/vendor/leaflet`). To use Google Maps, create an API key with the Maps JavaScript API, Places API (New) and Geocoding API enabled, restrict it to your domain, and paste it in Settings → Palihog Riders. With Google, customers can also search landmarks by name. Google's free monthly usage covers a small shop.

### Anti-scam measures
- Only logged-in customers with a verified email can order (verified mobile is optional and needs SMS).
- GCash orders aren't prepared until staff confirm the receipt. A reference number can't be reused, and staff are warned about duplicates.
- Unpaid GCash orders auto-cancel after the payment window (default 30 min).
- First-order cap (default ₱1,500). Pay on pickup only unlocks after a completed order. There's a limit on open orders per customer.
- Rate limits on login, registration, OTP, orders and uploads. CSRF protection, server-side pricing, and uploads stored outside the web root.
- Riders only see the customer's address and number after accepting. Staff can block customers or riders.

**Family gift exchange (`/wishlist/`):** a stand-alone page (no database) behind a family password. Each person chooses their name from a dropdown, makes a 4-digit PIN, and taps *Pick my name* to draw a random name (never their own, never one already picked). They can write a wish list for whoever picked them and come back with their PIN to see their pick again. The organizer uses a separate page, `/wishlist-org/`, that the family page doesn't link to. Its first visit sets the family password (not kept in the code). The organizer password is fixed: only its bcrypt hash is in `wishlist/api.php` (`ORGANIZER_HASH`), so change that constant to change it. There the organizer adds names, removes names nobody has picked yet, resets a forgotten PIN, and lets one person pick again if they picked by mistake (their old pick goes back into the draw unseen). On purpose, nothing shows who picked whom. Data is one JSON file, `cafresco-wishlist.json`, in the folder above `public_html` (or `.private/wishlist.json` if that isn't writable). Every pick holds an exclusive file lock, so two people picking at the same moment can't get the same name.

## Deploying on Hostinger

1. **Database:** hPanel → Databases → create a MySQL database and user.
2. **Config:** copy `config.sample.php` to `cafresco-config.php` in the folder *above* `public_html` (e.g. `/home/<user>/domains/cafrescocafe.com/cafresco-config.php`) and fill it in. If you can't write there, use `public_html/.private/config.php` instead (it's blocked from the web).
3. **Code:** hPanel → Git (or the Hostinger GitHub integration) → deploy this repo's `main` branch into `public_html`. Each push redeploys.
4. **Install:** open `https://cafrescocafe.com/setup.html`, enter the `setup_token`, and create the owner account. Then clear `setup_token` in the config.
5. **Settings:** log in at `/admin/` → Settings: GCash name, number and QR, store hours, points, anti-scam rules. Then add rider companies (Riders) and products (or Products → Import from Loyverse).

Email goes out through a Hostinger mailbox (`mail.driver = smtp`). SMS is off by default (`sms.driver = none`). To turn on SMS OTP, create a Semaphore account (about ₱0.50 per SMS) and set `sms.driver = semaphore`.

## Notifications
Notifications are free and need no third-party push service. Open pages poll every 10–20 seconds and show in-app toasts plus system notifications (when allowed). Customers also get emails on key status changes. Staff should keep the back office open on the counter device, and riders keep the rider page open or installed while online.

## Local development
```bash
# MySQL/MariaDB running locally with a database "cafresco"
cp config.sample.php config.local.php   # set db creds, mail.driver=log, sms.driver=log
php -S 127.0.0.1:8080 tests/router.php
# install: POST /api/setup (or open /setup.html), then run the API smoke test:
bash tests/smoke.sh
bash tests/palihog.sh   # Palihog bookings and the daily rider bill
```
