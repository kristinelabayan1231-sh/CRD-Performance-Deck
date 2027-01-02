<?php

/*
|--------------------------------------------------------------------------
| Permissions
|--------------------------------------------------------------------------
|
| Every permission a role can be given, grouped by module. Add a group
| here when a new module is built; it then appears in role creation.
| Creating and editing roles is reserved for Super Admins.
|
*/

$modules = [
    'User Access' => [
        'user_access.view' => 'View users and their roles',
        'user_access.manage' => 'Grant, change, disable and remove user access',
    ],
    'Settings · Product Consumption' => [
        'product_consumption.view' => 'View products and their keywords',
        'product_consumption.manage' => 'Add, edit and delete products',
        'product_consumption.srp' => 'Set each product\'s SRP (sets its CLTV in the Customer Database)',
        'product_consumption.tsd' => 'Add, edit and remove TSD upsell products (counted in the CRAs\' gross sales)',
    ],
    'Settings · Testing Products' => [
        'product_stage.manage' => 'Mark each product as Testing or Existing',
    ],
    'Settings · Pancake Pages' => [
        'pancake_pages.manage' => 'View, add and edit the Pancake pages and their access tokens',
    ],
    'Settings · Pancake Accounts' => [
        'pancake_accounts.manage' => 'Set the CRD team\'s Pancake accounts counted by the Customer Database',
    ],
    'Settings · Sales Goals' => [
        'sales_goals.manage' => 'Set the CRA daily sales goal and the CRD monthly sales goal',
    ],
    'Settings · Segmentation Tracker' => [
        'segmentation_options.manage' => 'Edit the Segmentation Tracker dropdown choices (status, repeat purchase, customer tagging, feedback)',
    ],
    'Settings · Niche' => [
        'niches.manage' => 'Create niches (a set of products) and assign CRAs to them: a CRA in a niche gets only its products\' leads',
    ],
    'Settings · Daily I.S.' => [
        'daily_is_products.manage' => 'Deactivate Daily I.S. products (a deactivated product shows only on a day it has sales, labelled Deactivated)',
    ],
    'Settings · Connections' => [
        'connections.check' => 'Run the connection check (database, Shecom, Pancake) from the server',
    ],
    'Settings · API Keys' => [
        'api_keys.manage' => 'Make and revoke the keys other departments use to read CRD\'s daily figures and payroll (MC / salaries) through the API',
    ],
    'Segmentation Tracker' => [
        'segmentation.view' => 'View own assigned leads and update their status',
        'segmentation.view_all' => 'View all leads and filter by CRA',
        'segmentation.manage' => 'Reassign leads, change any status and sync leads from the API',
        'segmentation.transfer' => 'Transfer backlog (unprocessed) leads between CRAs',
    ],
    'Exclusive Lead Tracker' => [
        'exclusive_leads.view' => 'View own exclusive leads and goals',
        'exclusive_leads.view_all' => 'View every exclusive CRA',
        'exclusive_leads.manage' => 'Transfer CRAs into and out of the Exclusive Lead Tracker',
        'exclusive_leads.limits' => 'Set the leads a day, leads a month and orders a day',
    ],
    'Segmentation Productivity' => [
        'productivity.view' => 'View own productivity numbers',
        'productivity.view_all' => 'View and compare every CRA, and sync Pancake data',
    ],
    'Conversion Breakdown' => [
        'conversion.view' => 'View own broadcast and segmentation conversions',
        'conversion.view_all' => 'View and compare every CRA, and sync Pancake data',
    ],
    'Report Summary' => [
        'report_summary.view' => 'View the Report Summary: every CRA\'s weekly, month-to-date and daily orders, sales and per-CRA averages',
    ],
    'Running Sales' => [
        'running_sales.view' => 'View every CRA\'s running sales (overall and per product) against their daily goal',
        'running_sales.refresh' => 'Refresh the running sales now with Pancake\'s latest orders',
    ],
    'Presentation Board' => [
        'presentation_board.view' => 'View the CRD team\'s year so far: leads, customers added and lost, rates, sales and top products',
    ],
    'Call Recordings' => [
        'call_recordings.view' => 'View and play own call recordings and AHT (average call length)',
        'call_recordings.view_all' => 'View and play every CRA\'s call recordings and compare their AHT',
    ],
    'Settings · Call Recordings' => [
        'call_recordings.manage' => 'Connect the Google Drive that keeps the recordings and create each CRA phone\'s upload token',
    ],
    'SMS Reminders' => [
        'sms_reminders.view' => 'View own customers due a text, leave customers out, send them now, set own sending schedule, keep own SMS templates, promos and name in texts, and work own Conversations, Opted out, Ready to order, Orders Confirmed and AI Performance',
        'sms_reminders.view_all' => 'View and work every CRA\'s texts, replies, Conversations, Ready to order, Orders Confirmed and AI Performance, and see or edit any CRA\'s templates and promos',
        'sms_reminders.manage' => 'Settings → SMS Reminders: restock texts on/off, default schedule, each CRA\'s phone and schedule, daily cap, test text',
    ],
    'AI Agent' => [
        'sms_ai.manage' => 'Settings → SMS Reminders → AI follow-up agent (trackers, what it answers on its own, monthly spend limit) and CRA shifts (turn the AI on or off per CRA, set shift times)',
        'sms_ai.simulate' => 'Conversations → Simulation: test a made-up chat with the AI agent (no real text is sent)',
    ],
    'Pancake Chats' => [
        'pancake_chats.view' => 'Open Pancake Chats → Inbox: every active page\'s chats with customers who have a phone number and a delivered order, their latest messages and orders (read only: replies are sent in Pancake)',
        'pancake_chats.team_shortcuts' => 'Pancake Chats → Shortcuts: add, change and delete the Team "/" shortcuts everyone can use (everyone edits their own)',
        'pancake_chats.ai_manage' => 'Pancake Chats → Trial and Settings: start a page\'s AI trial, tick the daily checks, turn the AI off, and change each page\'s AI mode, the shortcuts the AI may send and its rules (the AI agent isn\'t connected yet)',
    ],
    'On Duty' => [
        'on_duty.view' => 'See who is on duty and off today (the list behind the sidebar\'s "CRA on duty") and every CRA\'s schedule (CRA Schedule)',
        'on_duty.manage' => 'Change any CRA\'s day in the CRA Schedule (Absent / Leave, Rest Day or on duty), past days included',
    ],
    'PC Report' => [
        'pc_report.view' => 'View own PC Report sets (each product\'s pages, per day)',
        'pc_report.view_all' => 'View every CRA\'s PC Report sets',
        'pc_report.manage' => 'Set each CRA\'s Creation/Update Time per page',
    ],
    'CVR Tracker' => [
        'cvr_tracker.view' => 'View and fill in own CVR Tracker (each day\'s reorders, upsell, type of order, point of contact and unconfirmed)',
        'cvr_tracker.view_all' => 'View and fill in every CRA\'s CVR Tracker',
    ],
    'Daily I.S.' => [
        'daily_is.view' => 'View own Daily I.S. (income statement per product, per day)',
        'daily_is.view_all' => 'View the department\'s and every CRA\'s Daily I.S.',
    ],
    'Actual Income' => [
        'actual_income.view' => 'View the Actual Income (the month\'s overall CRD card and each CRA\'s card)',
        'actual_income.manage' => 'Type in the Actual Income amounts (each CRA\'s orders and sales, the CRD\'s Tax Allocation, Advertising Cost and operating costs)',
    ],
    'CRA Gross Sales & IBSC' => [
        'cra_gross_sales.view' => 'View CRA Gross Sales & IBSC (each CRA\'s Gross Sales and Net Income per month of a year)',
    ],
    'Monthly MNI' => [
        'mni.view' => 'View the Monthly MNI (each CRA\'s monthly targets and target income statement)',
        'mni.manage' => 'Type in the Monthly MNI targets (orders, conversion rate, AOV, percentages, Tax Allocation, Advertising Cost)',
    ],
    'Product Performance' => [
        'product_performance.view' => 'View Product Performance: every CRD account\'s sales, delivered, RTS and cancelled orders per product, with trends and insights',
    ],
    'Product Target Market' => [
        'product_target_market.view' => 'View Product Target Market (the ages of each product\'s customers, from "Age: 17" in their POS internal order notes, against Settings → Age Bracket) and fetch the last 3 months\' noted ages',
    ],
    'Order Database' => [
        'order_database.view' => 'View own CRA\'s Performance and Product Report (Pancake POS orders per status, product, cost and delivery rates)',
        'order_database.view_all' => 'View every CRD account\'s orders and filter by CRA',
    ],
    'CRD - MC' => [
        'monthly_cost.manage' => 'View and edit CRD - MC: every position\'s salary, the shared salaries, benefits and the monthly cost',
    ],
    'Customer Database' => [
        'customers.view' => 'View every FSD- and CRD-delivered customer, their orders and product CLTV',
        'customers.merge' => 'Merge contact numbers that belong to the same customer, and undo a merge',
        'customers.high_value.view' => 'View the High AOV CVR & VIP lists (without the rest of the Customer Database)',
        'customers.high_value.edit' => 'Claim High AOV / VIP customers as theirs and set their point of contact and remarks',
        'customers.high_value.assign' => 'Set or change any High AOV / VIP customer\'s CRA',
        'customers.details.manage' => 'Show or hide customers\' names and numbers for everyone (Settings → Customer Database), and see them while they\'re hidden',
    ],
];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Super Admin
    |--------------------------------------------------------------------------
    |
    | This Google account is always a super admin. It is created on first
    | sign-in and cannot be demoted, disabled or removed from User Access.
    |
    */

    'super_admin_email' => strtolower((string) env('SUPER_ADMIN_EMAIL', 'kristinelabayan1231@gmail.com')),

    'modules' => $modules,

    'permissions' => array_merge(...array_values($modules)),

];
