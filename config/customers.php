<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Delivered from
    |--------------------------------------------------------------------------
    |
    | The Customer Database covers deliveries from this day on: older
    | deliveries are neither saved nor counted.
    |
    | The logistics retention report starts on logistics_from; the days before
    | it come from Pancake POS deliveries, CRD = sold by a CRD account.
    |
    */

    // The Customer Database, High AOV & VIP and Churn pages: a view not cached yet is prepared in the background
    // (customers:prepare-view) rather than worked out in the page, which takes longer than the server allows.
    'prepare_in_background' => env('CUSTOMERS_PREPARE_IN_BACKGROUND', true),

    'delivered_from' => '2026-01-01',

    'logistics_from' => '2026-04-05',

    // Pancake seller accounts of the CRD team, current and past, besides the CRA users' own
    // Pancake accounts (User Access). Orders they sold count as handled by a CRA.
    // Matched ignoring case and extra spaces.
    'crd_accounts' => [
        'CRD Joanne Maclang',
        'CRD Rej Vergara',
        'CRD JULY ANN',
        'CRD ANNA PACLIBARE 2',
        'CRD Rose-An Orbaneja',
        'CRD Lhei',
        'Lhea Gatdula',
        'CRD ANNA PACLIBARE',
        'CRD Joanna Paclibare',
        'CRD JULY DE LOS SANTOS',
        'CRD Sha Galano',
        'CRD Sharie',
    ],

    // Accounts used in FSD before their CRA moved to the CRD team: their orders count as CRD
    // (CRA sales, CRD leads) only from this day. Account => Y-m-d, matched like crd_accounts.
    'crd_accounts_from' => [
        'Lhea Gatdula' => '2026-07-29',
    ],

    /*
    |--------------------------------------------------------------------------
    | Product CLTV
    |--------------------------------------------------------------------------
    |
    | A product's customer lifetime value is its SRP (Settings → Product
    | Consumption) × this many units. A customer whose units × SRP reach it
    | is marked "Reached CLTV".
    |
    */

    'cltv_units' => 30,

    /*
    |--------------------------------------------------------------------------
    | High AOV CVR & VIP
    |--------------------------------------------------------------------------
    |
    | CRA-handled customers whose AOV (total spent ÷ delivered orders) is at
    | least high_aov_min are High AOV; those who reached a product's CLTV are
    | VIP. Each gets a CRA: claimed by a CRA, or the CRA their lead lands on.
    | A High AOV customer goes to the CRA of their first CRA-handled order at
    | which the running AOV of those orders reached high_aov_min (FSD orders
    | left out); cra_account_aliases counts a CRA's other Pancake accounts as
    | theirs for that (other account => the CRA's Pancake account). A CRA set
    | by an admin or manager always wins over the rule.
    | The choices are key => label.
    |
    */

    'high_aov_min' => 999,

    // Since 2026-12-01: a High AOV / VIP customer's CRA follows their own CRA by orders (most orders, the last CRA when
    // level; a claim wins) instead of the CRA saved from their first qualifying order, unless set by hand. Off = the
    // saved CRA, as before (then run customers:restore-high-value-cras to put the saved CRAs back).
    'high_value_follows_owner' => (bool) env('HIGH_VALUE_FOLLOWS_OWNER', true),

    /*
    | Orders of at least this amount are highlighted and bold in a customer's
    | order list (the customer pop-up and the Churn order history).
    */

    'big_order_min' => 20000,

    /*
    |--------------------------------------------------------------------------
    | Up for reassignment
    |--------------------------------------------------------------------------
    |
    | A CRA's customer (High AOV and VIP too) who hasn't ordered again within
    | reassign_after_days of their last delivery, or of being claimed, can be
    | claimed by another CRA (CRA Dashboard). Only deliveries from
    | reassign_from on, the day the rule started, count: a customer last
    | delivered before it never opens unless claimed.
    |
    */

    'reassign_after_days' => 30,

    'reassign_from' => '2026-11-11',

    'cra_account_aliases' => [
        'LHEA GATDULA' => 'CRD LHEI',
        'CRD JULY DE LOS SANTOS' => 'CRD JULY ANN',
        'CRD JOANNA PACLIBARE' => 'CRD ANNA PACLIBARE 2',
    ],

    'points_of_contact' => [
        'chat' => 'CHAT',
        'call' => 'CALL',
        'sms' => 'SMS/TEXT',
    ],

    'buyer_types' => [
        'personal' => 'Personal Use',
        'reseller' => 'Reseller',
    ],

    /*
    |--------------------------------------------------------------------------
    | Churn
    |--------------------------------------------------------------------------
    |
    | Days a CRD customer has after their supply runs out to order again
    | before the dashboard's churn rate counts them as lost (like the Cold
    | tag: no purchase 31+ days).
    |
    */

    'churn_grace_days' => 30,

    /*
    |--------------------------------------------------------------------------
    | Pancake POS order statuses
    |--------------------------------------------------------------------------
    |
    | status code => [label, badge classes], in the order the customer pop-up
    | lists them. Deleted orders (7) are left out.
    |
    */

    'pos_statuses' => [
        0 => ['New', 'bg-[#c6dbe1] text-[#0a53a8]'],
        17 => ['Waiting for confirmation', 'bg-[#c6dbe1] text-[#0a53a8]'],
        11 => ['Waiting for goods', 'bg-[#ffe5a0] text-[#473821]'],
        20 => ['Purchased', 'bg-[#ffe5a0] text-[#473821]'],
        12 => ['Waiting for print', 'bg-[#ffe5a0] text-[#473821]'],
        13 => ['Printed', 'bg-[#ffe5a0] text-[#473821]'],
        1 => ['Confirmed', 'bg-[#ffe5a0] text-[#473821]'],
        8 => ['Packing', 'bg-[#ffe5a0] text-[#473821]'],
        9 => ['Waiting for pickup', 'bg-[#ffe5a0] text-[#473821]'],
        2 => ['Shipped', 'bg-[#e6cff2] text-[#5a3286]'],
        3 => ['Delivered', 'bg-[#d4edbc] text-[#11734b]'],
        16 => ['Payment collected', 'bg-[#d4edbc] text-[#11734b]'],
        4 => ['Returning', 'bg-[#ffcfc9] text-[#b10202]'],
        15 => ['Partially returned', 'bg-[#ffcfc9] text-[#b10202]'],
        5 => ['Returned', 'bg-[#ffcfc9] text-[#b10202]'],
        6 => ['Canceled', 'bg-[#e6e6e6] text-[#3d3d3d]'],
    ],

    // Statuses whose products count as bought for product CLTV.
    'delivered_statuses' => [3, 16],

    /*
    |--------------------------------------------------------------------------
    | Orders from
    |--------------------------------------------------------------------------
    |
    | The first day of saved Pancake POS orders the Customer Database reads (a
    | customer's other orders: pending, canceled…). Orders start a week before
    | delivered_from: they are placed a few days before they are delivered.
    |
    */

    'backfill_from' => '2025-12-25',

];
