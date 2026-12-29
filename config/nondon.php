<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Return Policy (sale-time snapshot) + Approval Limit (Session 5.1)
    |--------------------------------------------------------------------------
    |
    | The return policy that is snapshotted into sale_invoices.return_policy_snapshot
    | at sale completion. The Returns module (Phase 5) enforces the 7-day window
    | using this snapshot — eligibility ALWAYS reads the invoice's snapshot
    | (the policy truth at sale time — BRD §11.1 "preserved for historical
    | eligibility"), never current config.
    |
    | The supervisor refund-approval limit (docs/19 §3.7 decision 7) lives in
    | the system_settings table (key `returns.refund_approval_limit`,
    | admin-editable via the existing system_settings.manage surface —
    | Session 5.4 writes it); config('nondon.refund_approval_limit') is the
    | DEFAULT FALLBACK only. A dedicated return_policies TABLE + admin
    | management UI is DEFERRED WITH A TRIGGER (decision 7): build it when
    | management needs per-product-category or time-varying policies — until
    | then a table with one active row would be speculative schema. This
    | docblock corrects the Phase 3 wording ("planned for Phase 5") per
    | docs/19 §Session 5.1 deliverable 8.
    |
    | return_period_days: the customer-return window (BRD §3.9 — 7 days).
    | defect_claim_period_days: defect-claim window (Phase 5 / damaged stock).
    | original_branch_only: returns must happen at the original sale branch.
    | refund_approval_limit: the supervisor-approval fallback (system_settings
    |   overrides it at runtime).
    |
    */

    'return_policy' => [
        'return_period_days' => (int) env('NONDON_RETURN_PERIOD_DAYS', 7),
        'defect_claim_period_days' => (int) env('NONDON_DEFECT_CLAIM_PERIOD_DAYS', 30),
        'original_branch_only' => true,
    ],

    'refund_approval_limit' => 5000,

    /*
    |--------------------------------------------------------------------------
    | Catalog bulk setup (owner request, 2026-12-28)
    |--------------------------------------------------------------------------
    |
    | Two upload systems keep the server load flat:
    |   1. Bulk product import — a filled Excel/CSV workbook (rows = products,
    |      Sizes cell = comma-separated labels, ONE price per product that
    |      every size shares, Image cell = file NAME only, e.g. 001.png).
    |      import_max_kb bounds the workbook upload.
    |   2. Bulk image upload — drag-and-drop photos (≤5 per drop, each
    |      < 1 MB) stored under product-images/ on the public disk with
    |      their original names. A file whose name equals a product's
    |      `image` value links to it automatically.
    |
    */

    'catalog' => [
        'import_max_kb' => (int) env('NONDON_CATALOG_IMPORT_MAX_KB', 2048),
        'product_image_max_kb' => (int) env('NONDON_PRODUCT_IMAGE_MAX_KB', 1024),
        'product_image_max_files' => (int) env('NONDON_PRODUCT_IMAGE_MAX_FILES', 5),
        'product_image_allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp'],
        'product_image_disk' => 'public',
        'product_image_dir' => 'product-images',
    ],

    /*
    |--------------------------------------------------------------------------
    | Expense Evidence (Session 6.5 — WF-22 step 3, docs/23 §3.7 decision 9)
    |--------------------------------------------------------------------------
    |
    | Expense evidence uploads to the PRIVATE disk (storage/app/private — never
    | storage/app/public, never the public storage symlink); the download is an
    | authorized controller route (ExpensePolicy::view). These bounds are the
    | config-backed validation the service enforces with NAMED messages.
    |
    | evidence_max_kb: the per-file ceiling (default 5 MB).
    | evidence_allowed_extensions: the accepted file kinds (photos + PDF) —
    |   matched against the CONTENT-guessed extension, never the client name.
    |
    */

    'expenses' => [
        'evidence_max_kb' => (int) env('NONDON_EXPENSE_EVIDENCE_MAX_KB', 5120),
        'evidence_allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Stock Count Evidence (Session 7.4 — WF-17 step 5c, docs/25 §Session 7.4)
    |--------------------------------------------------------------------------
    |
    | A submitted count's per-line evidence (optional) uploads to the PRIVATE
    | disk (storage/app/private — the 6.5 pattern; never the public disk or
    | the public symlink). The bounds are the same config-backed validation
    | the expense flow enforces, with NAMED messages.
    |
    */

    'stock_counts' => [
        'evidence_max_kb' => (int) env('NONDON_STOCK_COUNT_EVIDENCE_MAX_KB', 5120),
        'evidence_allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Point of Sale layout (docs/30)
    |--------------------------------------------------------------------------
    |
    | Two markup sets share the SAME PointOfSale/Checkout components:
    |   boutique — the dress-wall layout modelled on the owner's mockup
    |              (search row → product tiles with size chips → one sticky
    |              Sale/Customer panel that also collects the payment).
    |   classic  — the previous two-column screen (scan box, search box,
    |              cart table, checkout section below). Kept intact as the
    |              fallback: set NONDON_POS_LAYOUT=classic and the POS renders
    |              exactly as it did before, no code change needed.
    |
    */

    'pos' => [
        'layout' => env('NONDON_POS_LAYOUT', 'boutique'),
    ],

    /*
    |--------------------------------------------------------------------------
    | First admin's password (production hardening, 2026-12-29)
    |--------------------------------------------------------------------------
    |
    | AdminUserSeeder creates "admin" with the documented default password —
    | fine for a developer's laptop, a window nobody wants on a public server.
    | When NONDON_ADMIN_PASSWORD is set the seeder uses that instead, so the
    | first admin never has a publicly known password at all. One-time: the
    | value only applies when the admin row is being CREATED (firstOrCreate).
    | Read through config (not env()) so it works under `config:cache`.
    |
    */

    'seed_admin_password' => env('NONDON_ADMIN_PASSWORD'),

];
