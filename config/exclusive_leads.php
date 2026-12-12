<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Exclusive Lead Tracker
    |--------------------------------------------------------------------------
    |
    | CRAs transferred out of the Segmentation Tracker (Settings, users.exclusive_from).
    | Each day's list is daily_quota leads, except the days in quota_overrides. Days before
    | build_from keep the leads the CRA already had and are never topped up. All dates here
    | are lead days (real Nov 1, 2026 = lead day Oct 2). The page shows the real dates.
    | daily_quota, month_target and confirmed_orders_per_day apply until limits are set in
    | the page's Settings (ExclusiveLimits).
    |
    */

    'daily_quota' => 250,

    // Lead days Oct 2–5, 2026 (real Nov 1–4) ran at the old 100 a day.
    'quota_overrides' => [
        '2026-10-02' => 100,
        '2026-10-03' => 100,
        '2026-10-04' => 100,
        '2026-10-05' => 100,
    ],

    // Lead day Oct 7, 2026 = real Nov 6.
    'build_from' => '2026-10-07',

    // From this lead day (real Nov 8) the month is a flat target of different leads, handed out at the daily quota, and
    // leftovers no longer use up the day's quota. The leads qualifying for the rest of the month are held for the CRA.
    'flat_month_from' => '2026-10-09',

    // The goal is constant; the days of a month may plan fewer (November 2026 plans 6,900).
    'month_target' => 7000,

    // From this real day (Dec 7, 2026) a month's target is split: up to leftover_share_percent of it from the leftovers
    // carried into the month's first day (the oldest; the extra untouched ones go back to the pool for the month), the rest
    // new leads spread evenly over the month's days, at most the daily quota a day. A CRA with fewer leftovers gets more new.
    'leftover_split_from' => '2026-12-07',
    'leftover_share_percent' => 50,

    // Leads held for the CRA's days ahead: auto_hold kept held on their own, a supervisor's "Load more" holds hold_step
    // more, never past what's left of the month's target. The pool is read a batch at a time, never all at once.
    'auto_hold' => 1000,
    'hold_step' => 500,

    'repeat_goal_percent' => 20,

    // Real day the exclusive CRA also started catering Pancake (normal) leads. From it her own POS sales stay off her
    // exclusive lists, so only her exclusive leads' customers count as exclusive sales (CVR Tracker, CRA Dashboard);
    // before it every sale of hers was exclusive work.
    'pancake_leads_from' => '2026-11-18',

    // Real day from which an exclusive CRA's FSD leads come only from their FSD accounts (Settings): no random FSD leads.
    'fsd_accounts_only_from' => '2026-12-01',
    // Real day from which ownership rules may move leads between exclusive CRAs: a lead a CRA already had on their list
    // before it stays with them (Joanna's November leads, supervisor's request on Dec 1, 2026).
    'keep_listed_before' => '2026-12-01',
    // Last real day her confirmed orders also count her normal (non-exclusive) orders: November 2026 counts every order of
    // hers; from December only orders from her exclusive leads count (user's rule, Dec 2, 2026).
    'normal_orders_count_until' => '2026-11-30',

    // Unpublished pages whose old customers were split evenly across the CRAs (leads:import-page, Dec 3, 2026): each day
    // up to daily_share of a CRA's list comes from their share, ahead of the other new leads, until it runs out.
    'page_leads' => [
        'daily_share' => (int) env('EXCLUSIVE_PAGE_DAILY_SHARE', 50),
        // Pancake page id => name. Orders saved without a page id are matched by the name.
        'pages' => [
            '261292867075132' => 'Clear Eye Sight',
            '686749144520441' => 'Clear Sight Eye Relief PH',
        ],
    ],

    // Free buddy accounts (supervisor, Dec 10, 2026): FSD accounts no single CRA has. Their customers no CRA has sold to,
    // whose leads nobody has, are dealt out evenly to the active exclusive CRAs, newest delivery first, and set aside for
    // that CRA like a page split (leads:split-shared-buddy, nightly). They come through the same daily share as page leads.
    'shared_buddies' => [
        'accounts' => ['FRANCIS GONZALES'],
    ],

    // CRAs whose own customers come freshest first (supervisor, Dec 10, 2026: Lhea only): held and listed newest delivery
    // first, a fresh customer of theirs swapped in for their oldest held lead, and last_products at the bottom of their list
    // and texted last. fresh_days: how far back a delivery counts as fresh; swap_per_run: most swaps a day.
    'freshest_first' => [
        'cras' => array_values(array_filter(array_map('intval', explode(',', (string) env('EXCLUSIVE_FRESHEST_FIRST_CRAS', '5'))))),
        'last_products' => ['GINSENG SERUM', 'Scar Erase'],
        'fresh_days' => 120,
        'swap_per_run' => 1000,
    ],

    // A daily target: the month's is this × her working days (days off have none).
    'confirmed_orders_per_day' => 54,

    // This module's High AOV line. customers.high_aov_min stays the rule for every other CRA.
    'high_aov_min' => 895,

    // The POS order tag the page's Tag column looks for on a customer's orders.
    'order_tag' => [
        'id' => (int) env('PANCAKE_TAG_EXCLUSIVE', 749),
        'name' => 'CRD - ANNA (EXCLUSIVE LEADS)',
    ],

];
