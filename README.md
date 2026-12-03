# Sedapur

A mobile-first web app (installable PWA) for a fridge shared by a household or boarding house (kos): track expiry dates, enforce fridge capacity, use ingredients before they go to waste, generate AI recipes & weekly meal plans, and see how much money is thrown away each month.

Group 7\
Cloud Computing\
Alvaro Grevi Kumesan\
Hans Vere Liem\
Joel Christopher Gerald Tjokrowiharjo

## Feature progress

Every screen is built from the Figma design (phone and desktop layouts) with the warm terracotta and emerald palette and keyboard/contrast accessibility support. All 12 core features — authentication & profile management, household sharing with fridge capacity limits, fridge CRUD & live Realtime sync, receipt and fridge photo Vision scanning, AI recipes & 7-day weekly meal plans, shared shopping list with automatic missing-ingredient sync, personal & fridge nutrition tracking, activity history, food waste analytics with AI summary, scheduled email reminders, and offline-installable PWA — are connected to Supabase, Gemini, FatSecret, and TKPI. Ingredients are shown as text with a category label (no emoji), because Unicode food emoji only cover about 59% of the 1,146 TKPI ingredients.

| # | Feature | UI | Backend / data |
| --- | --- | --- | --- |
| 1 | Sign up, sign in, sign out & profile | Done | Done: email + password through Supabase Auth, automatic session refresh, route protection, `/sesi/token` for browser Realtime, and editable profile display name (`public.profiles` + Auth metadata). Google sign-in was removed by agreement with the lecturer. |
| 2 | Shared fridge, capacity limit & invite code | Done | Done: `households` (with owner-configurable `fridge_capacity` limit and Postgres `BEFORE INSERT` guard), `household_members`, `profiles`, and `food_items` with Row Level Security. Create/join via invite code, member management (kick/leave), full fridge CRUD (add, edit, partial use slider/RPC, cooked/discarded), and live Supabase Realtime sync. |
| 3 | Receipt scan (Gemini Vision) | Done | Done: uploads receipt photos to private Supabase Storage bucket (`receipts`), extracts items with a queued Gemini job (`ProcessReceiptScan`), household RLS on `receipt_scans`, Rupiah price normalization, editable review screen with capacity checks, and saves selected items to `food_items`. |
| 4 | Fridge photo scan (Gemini Vision) | Done | Done: uploads fridge photos to private `fridge-photos` bucket, detects ingredients with `ProcessFridgeScan` (Gemini Vision), editable review screen with capacity checks, and saves selected items to `food_items`. |
| 5 | Manual input + ingredient lookup | Done | Done: saves to `food_items` with category shelf-life defaults and capacity enforcement; item detail displays TKPI nutrition per 100 g. Nutrition search API `/api/nutrition/search` (FatSecret, then TKPI) is ready. |
| 6 | Expiry tracking + email reminder | Done (including live preview) | Done: expiring items shown on Home and Fridge; Supabase Edge Function (`daily-reminder`) + `pg_cron` sends daily expiry/inactivity reminders and weekly summaries via SMTP. |
| 7 | Recipes + weekly AI meal plan | Done | Done: `recipes`, `recipe_ingredients`, `meal_plans`, and `meal_plan_items` with household RLS. Gemini generates Indonesian home recipes and 7-day meal plans (`pagi`/`siang`/`malam`) prioritizing near-expiry ingredients, with portion calorie logging to `/gizi` and week navigation. |
| 8 | Shared shopping list + auto-sync | Done | Done: `shopping_list_items` with RLS, full CRUD (add, check/uncheck, delete) via Supabase Data API, live Supabase Realtime sync across household members, and automatic insertion of missing ingredients from the weekly meal plan and recipes. |
| 9 | Calories and nutrition | Done | Done: FatSecret + full TKPI table (1,146 ingredients, `pg_trgm` fuzzy & bracket-aware search), personal intake tracking (`consumption_logs` + `consumption_daily` view), and household fridge nutrition aggregation (`FridgeNutritionService`) on `/gizi`. |
| 10 | Activity history | Done | Done: Postgres trigger records added, used, edited, cooked, and discarded items into `activity_logs`, shown on `/riwayat` and Home. |
| 11 | Food waste analytics + AI summary | Done | Done: monthly wasted value, cooked/discarded counts, 6-month chart, and top wasted items from Postgres security-invoker views (`FoodWasteService`), plus Gemini monthly waste reflection (`WasteSummaryService`). |
| 12 | Installable PWA + offline fallback | Done | Done: PNG/maskable/Apple touch icons, `manifest.webmanifest`, static-asset Service Worker (`public/sw.js`), and offline fallback page (`public/offline.html`). |

## Tech Stack

### In use

| Part | Owner |
| --- | --- |
| Frontend: Laravel 12 Blade + Tailwind CSS v4, accessibility, installable PWA (icons, manifest, Service Worker, offline page) | Hans |
| Supabase PostgreSQL + Row Level Security (`private` helpers, column-level grants, `receipt_scans` RLS, `activity_logs` trigger, security-invoker views, `consumption_logs`, Supabase Advisor fixes) | Grevi |
| Supabase Auth (email + password, session refresh, household middleware, profile updates) | Hans |
| Supabase Data API (REST + RPC with the user's access token, so RLS applies) | Joel |
| Supabase Realtime (`postgres_changes` via `@supabase/supabase-js` & `/sesi/token` for live shopping list and fridge sync) | Hans |
| Supabase Storage (private household buckets `receipts` & `fridge-photos` with signed URLs) | Grevi |
| Supabase Edge Functions + `pg_cron` (`daily-reminder` daily & weekly emails via SMTP) | Grevi |
| Gemini API (Gemini 3.5 Flash-Lite) for receipt & fridge scanning, AI waste summary, recipes, and 7-day weekly meal plans | Joel |
| FatSecret Platform API + TKPI table (Kemenkes, 1,146 items) & fridge nutrition aggregation | Joel |
| CloudPanel + GitHub Actions CI/CD (`.github/workflows/deploy.yaml`) | Joel |

## How to run

```bash
composer install
cp .env.example .env
php artisan key:generate
npm install
npm run build
```

Fill in the Supabase (`DB_*`, `SUPABASE_*`), FatSecret (`FATSECRET_*`), and Gemini (`GEMINI_API_KEY`, `GEMINI_MODEL`) values in `.env`.

The shared Supabase database is already migrated and seeded, so `php artisan migrate` only reports "Nothing to migrate". Never run `migrate:fresh` against it: it deletes every table. For a new, empty Supabase project:

```bash
php artisan migrate
php artisan db:seed --class=TkpiItemsSeeder
```

With Laravel Herd, open `http://sedapur.test`. To process receipt and fridge scans locally, run the queue worker in a separate terminal (or set `QUEUE_CONNECTION=sync` locally):

```bash
php artisan queue:work
```

Without Herd (for example on Windows when `php artisan serve` fails), run these in separate terminals and open `http://127.0.0.1:8000`:

```bash
php -S 127.0.0.1:8000 -t public
npm run dev
```

For local development, `SESSION_DRIVER=file`, `CACHE_STORE=file`, and `MAIL_MAILER=log` keep each page load fast and independent of SMTP.

## Pages

| URL | Screen |
| --- | --- |
| `/masuk`, `/daftar`, `/rumah/mulai` | Sign in, sign up, create (with fridge capacity) or join a household |
| `/` | Home (fridge capacity, expiring items, waste stats, today's meal plan, personal calories, recent activity) |
| `/kulkas`, `/kulkas/{id}`, `/kulkas/{id}/ubah` | Fridge with live Realtime & capacity bar, item detail + partial use slider, edit item |
| `/items/manual` | Manual ingredient input (with shelf-life estimate & capacity check) |
| `/scan/{scan}/processing`, `/scan/{scan}/hasil`, `/scan/{scan}/gagal` | Receipt scan in progress, editable review results, scan failed |
| `/fridge-scan/{scan}/processing`, `/fridge-scan/{scan}/review`, `/fridge-scan/{scan}/failed` | Fridge photo scan in progress, editable review results, scan failed |
| `/menu`, `/resep`, `/resep/{id}` | AI 7-day weekly meal plan, AI & saved recipes, recipe detail (missing ingredients to shopping list & portion logging) |
| `/belanja` | Shared shopping list (live Realtime + automatic sync from weekly meal plan) |
| `/gizi` | Personal daily calories & consumption logs + household fridge nutrition breakdown |
| `/food-waste` | Monthly food waste analytics & Gemini reflection summary |
| `/riwayat` | Trigger-backed household activity history |
| `/rumah` | Household & account (profile edit, invite code, fridge capacity setting, member management) |
| `/pratinjau/email-pengingat` | Live preview of the daily reminder email |
| `/offline.html` | Static offline fallback page served by the Service Worker |

## Structure

- `app/Services/SupabaseService.php` — Supabase Auth (`/auth/v1`), Data API (`/rest/v1`, including bulk `insertMany`), RPC, and Storage (`/storage/v1`) calls using the publishable key and the user's access token.
- `app/Services/HouseholdService.php`, `app/Http/Controllers/HouseholdController.php` — create a household (with fridge capacity), join with an invite code, update capacity and profile name, manage members, leave household.
- `app/Services/FoodItemService.php`, `app/Http/Controllers/FridgeController.php` — fridge CRUD, capacity summary & checks, partial usage RPC, status changes, and TKPI nutrition lookup on item detail.
- `app/Services/GeminiRecipeService.php`, `app/Services/RecipeService.php`, `app/Http/Controllers/RecipeController.php` — AI recipe generation, saving/deleting, adding missing ingredients to shopping list, and logging eaten portions.
- `app/Services/GeminiMealPlanService.php`, `app/Services/MealPlanService.php`, `app/Http/Controllers/MealPlanController.php` — AI 7-day meal plan generation, week navigation, and automatic syncing of missing ingredients to the shopping list.
- `app/Services/ShoppingListService.php`, `app/Http/Controllers/ShoppingListController.php` — shared shopping list CRUD and partial list endpoint for Realtime reloads.
- `app/Services/ConsumptionService.php`, `app/Http/Controllers/ConsumptionController.php`, `app/Services/FridgeNutritionService.php` — personal consumption tracking and household fridge nutrition aggregation.
- `app/Services/FoodWasteService.php`, `app/Services/WasteSummaryService.php`, `app/Services/ActivityLogService.php` — monthly food waste views, Gemini waste summary, and trigger-backed activity timeline.
- `app/Services/GeminiReceiptService.php`, `app/Jobs/ProcessReceiptScan.php`, `app/Http/Controllers/ReceiptScanController.php`, `app/Support/ReceiptPriceNormalizer.php` — receipt photo upload, async Gemini extraction, review, and save to fridge.
- `app/Services/GeminiFridgeService.php`, `app/Jobs/ProcessFridgeScan.php`, `app/Http/Controllers/FridgeScanController.php` — fridge photo upload, async Gemini Vision extraction, review, and save to fridge.
- `app/Http/Controllers/AuthController.php`, `app/Http/Requests/` — sign in, sign up, sign out, `/sesi/token`, and Form Request validation.
- `app/Http/Middleware/` — `supabase.auth` (signed in + token refresh + 401 for JSON/AJAX), `supabase.guest`, `household` (has an active household).
- `app/Support/SupabaseSession.php` — the user's Supabase session stored server-side in the Laravel session.
- `app/Http/Controllers/NutritionController.php`, `app/Services/NutritionLookupService.php`, `FatSecretService.php`, `TkpiService.php` — nutrition lookup.
- `app/Support/DemoData.php`, `app/Http/Controllers/PageController.php` — formatting helpers, category constants, dashboard, nutrition, waste, activity, and live email preview.
- `database/migrations/` — Laravel tables, `tkpi_items`, `households` (with `fridge_capacity` & guard trigger), `profiles` (with self-update RLS), `food_items`, `receipt_scans`, `fridge_scans`, storage buckets/policies, `shopping_list_items`, `activity_logs`, `food_waste` views, `consumption_logs`, `recipes`, `meal_plans`, and `pg_cron` schedule.
- `database/data/tkpi.csv`, `database/seeders/TkpiItemsSeeder.php` — 1,146 TKPI ingredients (Kemenkes, via the cleaned dataset of the Jatim Melaju 2026 research team).
- `supabase/functions/daily-reminder/index.ts` — Supabase Edge Function for daily expiry/inactivity reminders and weekly summaries.
- `resources/views/components/layouts/` — `app` layout (sidebar + bottom nav) and `guest` layout (sign-in pages).
- `resources/css/app.css` — warm terracotta & emerald colour tokens, keyboard focus rings, and utility components (`btn-*`, `card`, `input`, `chip`, `badge`).
- `resources/js/` — `app.js` (dialogs, invite code boxes, share/copy, capacity presets, SW registration), `realtime-list.js` (Supabase Realtime for `/belanja` and `/kulkas`), `receipt-review.js`.
- `public/manifest.webmanifest`, `public/sw.js`, `public/offline.html`, `public/icons/`, `public/apple-touch-icon.png` — PWA manifest, icons, static-asset Service Worker, and offline page.

## Tests

```bash
npm run build
php artisan test
```

Tests run on an in-memory SQLite database and fake every call to Supabase, FatSecret, and Gemini, so they never touch the shared database. `npm run build` is needed first, otherwise page tests fail with `ViteManifestNotFoundException`.
