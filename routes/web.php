<?php

use App\Http\Controllers\ActualIncomeController;
use App\Http\Controllers\AgeBracketController;
use App\Http\Controllers\AiPerformanceController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\BacklogTransferController;
use App\Http\Controllers\CallRecordingController;
use App\Http\Controllers\CallRecordingSettingController;
use App\Http\Controllers\CancelledOrderController;
use App\Http\Controllers\ConnectionCheckController;
use App\Http\Controllers\ConversionBreakdownController;
use App\Http\Controllers\CraAlertSettingsController;
use App\Http\Controllers\CraDashboardController;
use App\Http\Controllers\CraGrossSalesController;
use App\Http\Controllers\CraScheduleController;
use App\Http\Controllers\CustomerChurnController;
use App\Http\Controllers\CustomerDatabaseController;
use App\Http\Controllers\CustomerDetailsSettingController;
use App\Http\Controllers\CustomerPrivacyController;
use App\Http\Controllers\CvrTrackerController;
use App\Http\Controllers\DailyIncomeStatementController;
use App\Http\Controllers\DailyIsSettingController;
use App\Http\Controllers\DashboardBoardController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardLiveController;
use App\Http\Controllers\DutyScheduleController;
use App\Http\Controllers\ExclusiveFsaAccountController;
use App\Http\Controllers\ExclusiveLeadController;
use App\Http\Controllers\ExclusiveLeadDashboardController;
use App\Http\Controllers\ExclusiveLeadLimitController;
use App\Http\Controllers\ExclusiveLeadSettingController;
use App\Http\Controllers\ExclusiveLeadTagController;
use App\Http\Controllers\HighValueCustomerController;
use App\Http\Controllers\LeadAttemptController;
use App\Http\Controllers\LeadCallController;
use App\Http\Controllers\LeadChatController;
use App\Http\Controllers\LeadHandoverController;
use App\Http\Controllers\MonthlyCostController;
use App\Http\Controllers\MonthlyMniController;
use App\Http\Controllers\NicheController;
use App\Http\Controllers\OnDutyController;
use App\Http\Controllers\OptedOutController;
use App\Http\Controllers\OrderDatabaseController;
use App\Http\Controllers\OrderIssueRecheckController;
use App\Http\Controllers\OrdersConfirmedController;
use App\Http\Controllers\PancakeAccountController;
use App\Http\Controllers\PancakeChatSettingsController;
use App\Http\Controllers\PancakeInboxController;
use App\Http\Controllers\PancakePageController;
use App\Http\Controllers\PancakeReadyController;
use App\Http\Controllers\PancakeReservationController;
use App\Http\Controllers\PancakeShortcutController;
use App\Http\Controllers\PancakeTrialController;
use App\Http\Controllers\PcReportController;
use App\Http\Controllers\PresentationBoardController;
use App\Http\Controllers\PresentationBoardCustomersController;
use App\Http\Controllers\PresentationBoardTextingController;
use App\Http\Controllers\ProductConsumptionController;
use App\Http\Controllers\ProductPerformanceController;
use App\Http\Controllers\ProductPhotoController;
use App\Http\Controllers\ProductQtyDisplayController;
use App\Http\Controllers\ProductStageController;
use App\Http\Controllers\ProductTargetMarketController;
use App\Http\Controllers\ReadyToOrderController;
use App\Http\Controllers\RepeatPurchaseController;
use App\Http\Controllers\ReportSummaryController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\RunningSalesController;
use App\Http\Controllers\SalesGoalController;
use App\Http\Controllers\SegmentationController;
use App\Http\Controllers\SegmentationOptionController;
use App\Http\Controllers\SegmentationProductivityController;
use App\Http\Controllers\SegmentationSummaryController;
use App\Http\Controllers\SmsAiController;
use App\Http\Controllers\SmsAiFlowController;
use App\Http\Controllers\SmsAiSimulationController;
use App\Http\Controllers\SmsConversationController;
use App\Http\Controllers\SmsFollowUpController;
use App\Http\Controllers\SmsPromoController;
use App\Http\Controllers\SmsReasonController;
use App\Http\Controllers\SmsReminderController;
use App\Http\Controllers\SmsReminderSettingController;
use App\Http\Controllers\SmsReplyController;
use App\Http\Controllers\SmsReservationController;
use App\Http\Controllers\SmsScheduleController;
use App\Http\Controllers\SmsTemplateController;
use App\Http\Controllers\SpielController;
use App\Http\Controllers\UserAccessController;
use App\Http\Controllers\WeeklySegmentationController;
use App\Http\Controllers\WorkingDateController;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RememberTrackerCra;
use App\Models\Role;
use App\Support\SettingsTabs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Public: linked from the Google sign-in (consent) screen.
Route::view('/privacy', 'legal.privacy')->name('privacy');
Route::view('/terms', 'legal.terms')->name('terms');

Route::middleware('guest')->group(function () {
    Route::get('/login', [GoogleController::class, 'showLogin'])->name('login');
    Route::get('/auth/google/redirect', [GoogleController::class, 'redirect'])->name('auth.google.redirect');
    Route::get('/auth/google/callback', [GoogleController::class, 'callback'])->name('auth.google.callback');
});

Route::middleware(['auth', EnsureUserIsActive::class])->group(function () {
    // Home: a CRA opens on their CRA Dashboard, everyone else on the Dashboard.
    Route::get('/', fn () => redirect()->route(auth()->user()->role?->slug === Role::CRA ? 'cra-dashboard' : 'dashboard'))->name('home');
    Route::get('/my-dashboard', [CraDashboardController::class, 'index'])->name('cra-dashboard');
    Route::post('/my-dashboard/claims', [CraDashboardController::class, 'claim'])->middleware('throttle:30,1')->name('cra-dashboard.claim');
    Route::post('/my-dashboard/leads/{lead}/assign', [CraDashboardController::class, 'assign'])->middleware('can:segmentation.transfer')->name('cra-dashboard.assign');
    // After sign-in, whoever can open Pancake Chats picks a module: Performance Deck or Pancake Chats.
    Route::view('/workspace', 'workspace')->middleware('can:pancake_chats.view')->name('workspace');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/dashboard/live', DashboardLiveController::class)->name('dashboard.live');
    Route::get('/dashboard/board', DashboardBoardController::class)->middleware('can:daily_is.view_all')->name('dashboard.board');
    Route::get('/product-photos/{key}', ProductPhotoController::class)->where('key', '[a-z]+')->name('product-photos.show');
    Route::post('/logout', [GoogleController::class, 'logout'])->name('logout');
    Route::post('/order-issues/recheck', OrderIssueRecheckController::class)->middleware('throttle:6,1')->name('order-issues.recheck');

    Route::prefix('user-access')->group(function () {
        Route::middleware('can:roles.manage')->prefix('roles')->name('roles.')->group(function () {
            Route::get('/', [RoleController::class, 'index'])->name('index');
            Route::post('/', [RoleController::class, 'store'])->name('store');
            Route::patch('/{role}', [RoleController::class, 'update'])->name('update');
            Route::delete('/{role}', [RoleController::class, 'destroy'])->name('destroy');
        });

        Route::name('user-access.')->group(function () {
            Route::get('/', [UserAccessController::class, 'index'])->middleware('can:user_access.view')->name('index');

            Route::middleware('can:user_access.manage')->group(function () {
                Route::post('/', [UserAccessController::class, 'store'])->name('store');
                Route::patch('/{user}', [UserAccessController::class, 'update'])->name('update');
                Route::patch('/{user}/display-name', [UserAccessController::class, 'updateDisplayName'])->name('display-name');
                Route::patch('/{user}/pancake-account', [UserAccessController::class, 'updatePancakeAccount'])->name('pancake-account');
                Route::patch('/{user}/sells-as-cra', [UserAccessController::class, 'updateSellsAsCra'])->name('sells-as-cra');
                Route::delete('/{user}', [UserAccessController::class, 'destroy'])->name('destroy');
            });
        });
    });

    Route::prefix('segmentation')->name('segmentation.')->middleware('can:segmentation.view')->group(function () {
        Route::get('/', [SegmentationController::class, 'index'])->name('index');
        Route::get('/summary', [SegmentationController::class, 'summary'])->name('summary');
        Route::get('/weekly', [WeeklySegmentationController::class, 'index'])->name('weekly');
        // Summary moved to Segmentation → Segmentation Summary; old links still land there.
        Route::redirect('/overview', '/segmentation-summary');
        Route::get('/repeat-purchases', [RepeatPurchaseController::class, 'index'])->name('repeat-purchases');
        Route::post('/backlog/transfer', [BacklogTransferController::class, 'store'])->middleware('can:segmentation.transfer')->name('transfer');
        Route::patch('/leads/{lead}', [SegmentationController::class, 'update'])->name('update');
        Route::get('/leads/{lead}/orders', [SegmentationController::class, 'orders'])->name('orders');
        Route::get('/leads/{lead}/handover', [LeadHandoverController::class, 'show'])->name('handover.show');
        Route::post('/leads/{lead}/handover', [LeadHandoverController::class, 'store'])->name('handover.store');
        Route::get('/leads/{lead}/chat', LeadChatController::class)->middleware('throttle:30,1')->name('chat');
        Route::post('/leads/{lead}/call', LeadCallController::class)->middleware('throttle:20,1')->name('call');
        Route::post('/leads/{lead}/attempts', [LeadAttemptController::class, 'store'])->name('attempts.store');
        Route::delete('/leads/{lead}/attempts/today', [LeadAttemptController::class, 'destroy'])->name('attempts.destroy');
        Route::get('/pancake-reservations/lookup', [PancakeReservationController::class, 'lookup'])->middleware('throttle:60,1')->name('reservations.lookup');
        Route::post('/pancake-reservations', [PancakeReservationController::class, 'store'])->name('reservations.store');
        Route::patch('/pancake-reservations/{reservation}', [PancakeReservationController::class, 'update'])->name('reservations.update');
        Route::delete('/pancake-reservations/{reservation}', [PancakeReservationController::class, 'destroy'])->name('reservations.destroy');
        Route::post('/sync', [SegmentationController::class, 'sync'])->middleware('can:segmentation.manage')->name('sync');
        Route::post('/on-duty', [OnDutyController::class, 'store'])->name('on-duty');
        Route::put('/schedule', DutyScheduleController::class)->name('schedule');
    });

    Route::get('/exclusive-leads', [ExclusiveLeadController::class, 'index'])->middleware(['can:exclusive_leads.view', RememberTrackerCra::class])->name('exclusive-leads.index');
    Route::get('/exclusive-leads/dashboard', [ExclusiveLeadDashboardController::class, 'index'])->middleware('can:exclusive_leads.view_all')->name('exclusive-leads.dashboard');
    Route::get('/exclusive-leads/dashboard/phones', [ExclusiveLeadDashboardController::class, 'phones'])->middleware('can:exclusive_leads.view_all')->name('exclusive-leads.dashboard.phones');
    Route::post('/exclusive-leads/{cra}/hold', [ExclusiveLeadController::class, 'hold'])->middleware(['can:exclusive_leads.manage', 'throttle:20,1'])->name('exclusive-leads.hold');
    Route::get('/exclusive-leads/export', [ExclusiveLeadController::class, 'export'])->middleware('can:exclusive_leads.view')->name('exclusive-leads.export');
    Route::get('/exclusive-leads/phones', [ExclusiveLeadController::class, 'phones'])->middleware('can:exclusive_leads.view')->name('exclusive-leads.phones');
    Route::post('/exclusive-leads/leads/{lead}/order-tag', ExclusiveLeadTagController::class)->middleware(['can:exclusive_leads.view', 'throttle:30,1'])->name('exclusive-leads.order-tag');
    Route::delete('/exclusive-leads/leads/{lead}/order-tag', [ExclusiveLeadTagController::class, 'destroy'])->middleware(['can:exclusive_leads.manage', 'throttle:30,1'])->name('exclusive-leads.order-tag.destroy');

    Route::prefix('segmentation-productivity')->name('productivity.')->middleware('can:productivity.view')->group(function () {
        Route::get('/', [SegmentationProductivityController::class, 'index'])->name('index');
        Route::post('/sync', [SegmentationProductivityController::class, 'sync'])->middleware('can:productivity.view_all')->name('sync');
    });

    Route::prefix('cra-schedule')->name('cra-schedule.')->middleware('can:on_duty.view')->group(function () {
        Route::get('/', [CraScheduleController::class, 'index'])->name('index');
        Route::get('/peek', [CraScheduleController::class, 'peek'])->name('peek');
        Route::put('/', [CraScheduleController::class, 'update'])->middleware('can:on_duty.manage')->name('update');
    });

    // Pancake Chats → Inbox: read only for now; the list syncs only while the page is open.
    Route::prefix('pancake-chats')->name('pancake-chats.')->middleware('can:pancake_chats.view')->group(function () {
        Route::get('/', [PancakeInboxController::class, 'index'])->name('index');
        Route::get('/rows', [PancakeInboxController::class, 'rows'])->name('rows');
        Route::post('/sync', [PancakeInboxController::class, 'sync'])->middleware('throttle:12,1')->name('sync');
        Route::get('/{pancakeInboxChat}/chat', [PancakeInboxController::class, 'chat'])->middleware('throttle:60,1')->name('chat');
        Route::get('/{pancakeInboxChat}/info', [PancakeInboxController::class, 'info'])->middleware('throttle:60,1')->name('info');
        // Ready to Order: chats marked ready in the Inbox, Create order (the AI agent isn't connected yet).
        Route::post('/{pancakeInboxChat}/ready', [PancakeReadyController::class, 'mark'])->name('ready.mark');
        Route::get('/ready', [PancakeReadyController::class, 'index'])->name('ready.index');
        Route::post('/ready/{pancakeReadyOrder}/draft', [PancakeReadyController::class, 'draft'])->name('ready.draft');
        Route::post('/ready/{pancakeReadyOrder}/create', [PancakeReadyController::class, 'create'])->middleware('throttle:10,1')->name('ready.create');
        Route::post('/ready/{pancakeReadyOrder}/not-interested', [PancakeReadyController::class, 'notInterested'])->name('ready.not-interested');
        Route::post('/ready/{pancakeReadyOrder}/remove', [PancakeReadyController::class, 'remove'])->name('ready.remove');
        // Shortcuts: "/" saved replies, Team (supervisors edit) and each person's own; Power Text export can be pasted in.
        Route::get('/shortcuts', [PancakeShortcutController::class, 'index'])->name('shortcuts.index');
        Route::get('/shortcuts/list', [PancakeShortcutController::class, 'list'])->name('shortcuts.list');
        Route::post('/shortcuts', [PancakeShortcutController::class, 'store'])->name('shortcuts.store');
        Route::post('/shortcuts/import', [PancakeShortcutController::class, 'import'])->middleware('throttle:10,1')->name('shortcuts.import');
        Route::put('/shortcuts/{pancakeShortcut}', [PancakeShortcutController::class, 'update'])->name('shortcuts.update');
        Route::delete('/shortcuts/{pancakeShortcut}', [PancakeShortcutController::class, 'destroy'])->name('shortcuts.destroy');
        // Trial: a page's AI trial (daily checks, Turn the AI off) and Review drafts; Settings: pages' AI mode, AI
        // shortcuts, rules. The AI agent isn't connected yet.
        Route::get('/trial', [PancakeTrialController::class, 'index'])->name('trial.index');
        Route::post('/trial', [PancakeTrialController::class, 'start'])->middleware('can:pancake_chats.ai_manage')->name('trial.start');
        Route::post('/trial/{pancakeAiTrial}/off', [PancakeTrialController::class, 'turnOff'])->middleware('can:pancake_chats.ai_manage')->name('trial.off');
        Route::post('/trial/{pancakeAiTrial}/checks', [PancakeTrialController::class, 'saveChecks'])->middleware('can:pancake_chats.ai_manage')->name('trial.checks');
        Route::post('/drafts/{pancakeAiDraft}/right', [PancakeTrialController::class, 'markRight'])->name('drafts.right');
        Route::post('/drafts/{pancakeAiDraft}/wrong', [PancakeTrialController::class, 'markWrong'])->name('drafts.wrong');
        Route::post('/drafts/{pancakeAiDraft}/undo', [PancakeTrialController::class, 'undo'])->name('drafts.undo');
        Route::get('/settings', [PancakeChatSettingsController::class, 'pages'])->name('settings.pages');
        Route::put('/settings', [PancakeChatSettingsController::class, 'savePages'])->middleware('can:pancake_chats.ai_manage')->name('settings.pages.save');
        Route::get('/settings/shortcuts', [PancakeChatSettingsController::class, 'shortcuts'])->name('settings.shortcuts');
        Route::put('/settings/shortcuts', [PancakeChatSettingsController::class, 'saveShortcuts'])->middleware('can:pancake_chats.ai_manage')->name('settings.shortcuts.save');
        Route::get('/settings/rules', [PancakeChatSettingsController::class, 'rules'])->name('settings.rules');
        Route::put('/settings/rules', [PancakeChatSettingsController::class, 'saveRules'])->middleware('can:pancake_chats.ai_manage')->name('settings.rules.save');
    });

    Route::prefix('call-recordings')->name('call-recordings.')->middleware('can:call_recordings.view')->group(function () {
        Route::get('/', [CallRecordingController::class, 'index'])->name('index');
        Route::get('/{callRecording}/audio', [CallRecordingController::class, 'audio'])->name('audio');
    });

    // The CRA picked is remembered, so a link without ?cra= stays on the Exclusive Lead Tracker (RememberTrackerCra).
    Route::prefix('sms-reminders')->name('sms-reminders.')->middleware(['can:sms_reminders.view', RememberTrackerCra::class])->group(function () {
        Route::get('/', [SmsReminderController::class, 'index'])->name('index');
        Route::patch('/reminders/{restockReminder}', [SmsReminderController::class, 'update'])->name('update');
        Route::post('/reminders/{restockReminder}/text', [SmsReminderController::class, 'text'])->middleware('throttle:30,1')->name('text');
        Route::post('/bulk', [SmsReminderController::class, 'bulk'])->name('bulk');
        Route::post('/send-now', [SmsReminderController::class, 'sendNow'])->middleware('throttle:10,1')->name('send-now');
        Route::post('/stop', [SmsReminderController::class, 'stop'])->name('stop');
        Route::put('/auto-send', [SmsReminderController::class, 'autoSend'])->name('auto-send');
        Route::put('/window', [SmsReminderController::class, 'window'])->name('window');
        Route::put('/daily-limit', [SmsReminderController::class, 'dailyLimit'])->name('daily-limit');
        Route::get('/schedule', [SmsScheduleController::class, 'index'])->name('schedule.index');
        Route::put('/schedule', [SmsScheduleController::class, 'update'])->name('schedule.update');
        // Replies moved into Conversations; old links (and the YES alert) still land there.
        Route::get('/replies', fn (Request $request) => redirect()->route('sms-reminders.conversations.index', array_filter([
            'show' => $request->query('show') === 'reorder' ? 'reorder' : 'reply', 'cra' => $request->query('cra'),
        ])))->name('replies.index');
        Route::get('/conversations', [SmsConversationController::class, 'index'])->name('conversations.index');
        Route::prefix('/conversations/{phoneKey}')->name('conversations.')->where(['phoneKey' => '[0-9]+'])->group(function () {
            Route::get('/chat', [SmsConversationController::class, 'chat'])->name('chat');
            Route::post('/text', [SmsConversationController::class, 'text'])->middleware('throttle:30,1')->name('text');
            Route::post('/reordered', [SmsConversationController::class, 'reordered'])->name('reordered');
            Route::delete('/reordered', [SmsConversationController::class, 'undoReordered'])->name('reordered.undo');
            Route::post('/ready', [SmsConversationController::class, 'ready'])->name('ready');
            Route::post('/allow', [SmsConversationController::class, 'allow'])->name('allow');
            Route::post('/answered', [SmsConversationController::class, 'answered'])->name('answered');
            // A supervisor's "Remind CRA" on a customer left waiting (HandOverClock).
            Route::post('/remind', [SmsConversationController::class, 'remind'])->middleware('can:sms_reminders.view_all')->name('remind');
            Route::post('/call', [SmsConversationController::class, 'call'])->middleware('throttle:20,1')->name('call');
            Route::post('/ai-takeover', [SmsAiController::class, 'takeover'])->name('ai-takeover');
        });
        // Conversations → Simulation: a made-up chat with the AI follow-up agent (sms_ai.simulate, checked in the controller).
        Route::prefix('simulation')->name('simulation.')->group(function () {
            Route::get('/', [SmsAiSimulationController::class, 'index'])->name('index');
            Route::post('/', [SmsAiSimulationController::class, 'start'])->name('start');
            Route::post('/message', [SmsAiSimulationController::class, 'message'])->middleware('throttle:30,1')->name('message');
            Route::post('/order', [SmsAiSimulationController::class, 'order'])->name('order');
            Route::delete('/', [SmsAiSimulationController::class, 'reset'])->name('reset');
        });
        Route::patch('/conversations/reason/{restockReminder}', [SmsConversationController::class, 'reason'])->name('conversations.reason');
        // Opted out: customers who replied STOP or asked their CRA not to be texted.
        Route::get('/opted-out', [OptedOutController::class, 'index'])->name('opted-out.index');
        // Ready to order: customers who said YES, with their Pancake notes and orders, and Create order (a draft until Create makes it in Pancake POS).
        Route::prefix('ready')->name('ready.')->group(function () {
            Route::get('/', [ReadyToOrderController::class, 'index'])->name('index');
            Route::post('/{phoneKey}/draft', [ReadyToOrderController::class, 'draft'])->where('phoneKey', '[0-9]+')->name('draft');
            Route::post('/{phoneKey}/order', [ReadyToOrderController::class, 'create'])->where('phoneKey', '[0-9]+')->middleware('throttle:10,1')->name('create');
            Route::post('/{phoneKey}/note', [ReadyToOrderController::class, 'note'])->where('phoneKey', '[0-9]+')->middleware('throttle:20,1')->name('note');
            // Said yes, but not interested on the call: why, off the list.
            Route::post('/{phoneKey}/not-interested', [ReadyToOrderController::class, 'notInterested'])->where('phoneKey', '[0-9]+')->name('not-interested');
        });
        // Reserve: the day a customer's order is to be processed (or a new day), and Cancel reservation.
        Route::get('/reservations/{phoneKey}/form', [SmsReservationController::class, 'form'])->where('phoneKey', '[0-9]+')->name('reservations.form');
        Route::post('/reservations/{phoneKey}', [SmsReservationController::class, 'store'])->where('phoneKey', '[0-9]+')->name('reservations.store');
        Route::delete('/reservations/{smsReservation}', [SmsReservationController::class, 'destroy'])->name('reservations.destroy');
        Route::get('/follow-ups', [SmsFollowUpController::class, 'index'])->name('follow-ups.index');
        Route::post('/follow-ups/customer/{phoneKey}', [SmsFollowUpController::class, 'store'])->where(['phoneKey' => '[0-9]+'])->name('follow-ups.store');
        Route::patch('/follow-ups/{restockReminder}', [SmsFollowUpController::class, 'update'])->name('follow-ups.update');
        Route::delete('/follow-ups/{restockReminder}', [SmsFollowUpController::class, 'destroy'])->name('follow-ups.destroy');
        Route::get('/no-response', [SmsFollowUpController::class, 'noResponse'])->name('no-response');
        Route::get('/reasons', [SmsReasonController::class, 'index'])->name('reasons.index');
        Route::get('/orders-confirmed', [OrdersConfirmedController::class, 'index'])->name('orders-confirmed.index');
        // AI Performance: texts, replies, AI cost, orders from texts and the CVR check, per CRA and per day.
        Route::get('/ai-performance', [AiPerformanceController::class, 'index'])->name('ai-performance.index');
        Route::patch('/replies/{smsReply}', [SmsReplyController::class, 'handle'])->name('replies.handle');
        Route::post('/replies/{smsReply}/call', [SmsReplyController::class, 'call'])->middleware('throttle:20,1')->name('replies.call');
        Route::get('/reorder-alerts', [SmsReplyController::class, 'alerts'])->middleware('throttle:30,1')->name('reorder-alerts');
        // Sound alerts: each user's own settings (bell → Sound settings).
        Route::patch('/alert-settings', [CraAlertSettingsController::class, 'update'])->middleware('throttle:30,1')->name('alert-settings.update');

        // Each CRA's own templates and name in texts (SmsTemplateController keeps a CRA to hers).
        Route::prefix('templates')->name('templates.')->group(function () {
            Route::get('/', [SmsTemplateController::class, 'index'])->name('index');
            Route::post('/', [SmsTemplateController::class, 'store'])->name('store');
            Route::put('/name', [SmsTemplateController::class, 'name'])->name('name');
            // Her promos per product and promo message, offered by the AI agent (SmsPromoController keeps a CRA to hers).
            Route::put('/promo-message', [SmsPromoController::class, 'message'])->name('promo-message');
            Route::post('/promos', [SmsPromoController::class, 'store'])->name('promos.store');
            Route::put('/promos/{smsPromo}', [SmsPromoController::class, 'update'])->name('promos.update');
            Route::patch('/promos/{smsPromo}/toggle', [SmsPromoController::class, 'toggle'])->name('promos.toggle');
            Route::delete('/promos/{smsPromo}', [SmsPromoController::class, 'destroy'])->name('promos.destroy');
            Route::put('/{smsTemplate}', [SmsTemplateController::class, 'update'])->name('update');
            Route::delete('/{smsTemplate}', [SmsTemplateController::class, 'destroy'])->name('destroy');
        });
    });

    Route::prefix('conversion-breakdown')->name('conversion.')->middleware('can:conversion.view')->group(function () {
        Route::get('/', [ConversionBreakdownController::class, 'index'])->name('index');
        Route::get('/orders', [ConversionBreakdownController::class, 'orders'])->name('orders');
        Route::get('/cras/{cra}/orders', [ConversionBreakdownController::class, 'craOrders'])->name('cra-orders');
        Route::post('/sync', [ConversionBreakdownController::class, 'sync'])->middleware('can:conversion.view_all')->name('sync');
    });

    // Opened from the dashboard's Cancelled / Waiting tile only (no menu link).
    Route::get('/cancelled-orders', [CancelledOrderController::class, 'index'])->middleware('can:conversion.view')->name('cancelled-orders.index');

    Route::prefix('order-database')->name('order-database.')->middleware('can:order_database.view')->group(function () {
        Route::redirect('/', '/order-database/cra-performance')->name('index');
        Route::get('/cra-performance', [OrderDatabaseController::class, 'craPerformance'])->name('cra-performance');
        Route::get('/product-report', [OrderDatabaseController::class, 'productReport'])->name('product-report');
    });

    // Segmentation → Segmentation Summary: the tracker's leads added up; Product Performance's access, as before it moved.
    Route::get('/segmentation-summary', [SegmentationSummaryController::class, 'index'])->middleware('can:product_performance.view')->name('segmentation-summary.index');
    Route::get('/presentation-board', PresentationBoardController::class)->middleware('can:presentation_board.view')->name('presentation-board.index');
    Route::get('/presentation-board/texting', PresentationBoardTextingController::class)->middleware('can:presentation_board.view')->name('presentation-board.texting');
    Route::get('/presentation-board/customers', PresentationBoardCustomersController::class)->middleware('can:presentation_board.view')->name('presentation-board.customers');
    Route::get('/report-summary', [ReportSummaryController::class, 'index'])->middleware('can:report_summary.view')->name('report-summary.index');
    Route::get('/report-summary/quick-view', [ReportSummaryController::class, 'quickView'])->middleware('can:report_summary.view')->name('report-summary.quick-view');
    Route::prefix('running-sales')->name('running-sales.')->middleware('can:running_sales.view')->group(function () {
        Route::get('/', [RunningSalesController::class, 'index'])->name('index');
        Route::post('/refresh', [RunningSalesController::class, 'refresh'])->middleware('can:running_sales.refresh')->name('refresh');
    });
    Route::prefix('product-performance')->name('product-performance.')->middleware('can:product_performance.view')->group(function () {
        Route::get('/', [ProductPerformanceController::class, 'index'])->name('index');
        Route::get('/crd', [ProductPerformanceController::class, 'crd'])->name('crd');
        Route::get('/tsd', [ProductPerformanceController::class, 'tsd'])->name('tsd');
        Route::get('/testing', [ProductPerformanceController::class, 'testing'])->name('testing');
        Route::get('/trend', [ProductPerformanceController::class, 'trend'])->name('trend');
        // Moved to Segmentation → Segmentation Summary; old links (with their filters) still land there.
        Route::get('/segmentation-summary', fn (Request $request) => redirect()->route('segmentation-summary.index', $request->query()));
    });
    Route::prefix('product-target-market')->name('product-target-market.')->middleware('can:product_target_market.view')->group(function () {
        Route::get('/', [ProductTargetMarketController::class, 'index'])->name('index');
        Route::post('/ages', [ProductTargetMarketController::class, 'fetchAges'])->name('ages');
    });

    Route::prefix('pc-report')->name('pc-report.')->middleware('can:pc_report.view')->group(function () {
        Route::get('/', [PcReportController::class, 'index'])->name('index');
        Route::put('/rows', [PcReportController::class, 'update'])->name('rows.update');
        Route::post('/split', [PcReportController::class, 'split'])->middleware('can:pc_report.manage')->name('split');
        Route::delete('/split', [PcReportController::class, 'merge'])->middleware('can:pc_report.manage')->name('merge');
        Route::put('/entries', [PcReportController::class, 'entry'])->name('entries.update');
    });

    Route::prefix('monthly-mni')->name('mni.')->middleware('can:mni.view')->group(function () {
        Route::get('/', [MonthlyMniController::class, 'index'])->name('index');
        Route::put('/', [MonthlyMniController::class, 'update'])->middleware('can:mni.manage')->name('update');
    });

    Route::get('/daily-is', [DailyIncomeStatementController::class, 'index'])->middleware('can:daily_is.view')->name('daily-is.index');
    Route::put('/daily-is/returns', [DailyIncomeStatementController::class, 'updateReturns'])->middleware('can:daily_is.view_all')->name('daily-is.returns.update');
    Route::post('/daily-is/product-costs/refresh', [DailyIncomeStatementController::class, 'refreshProductCosts'])
        ->middleware(['can:daily_is.view_all', 'throttle:6,1'])->name('daily-is.product-costs.refresh');

    Route::prefix('actual-income')->name('actual-income.')->middleware('can:actual_income.view')->group(function () {
        Route::get('/', [ActualIncomeController::class, 'index'])->name('index');
        Route::put('/', [ActualIncomeController::class, 'update'])->middleware('can:actual_income.manage')->name('update');
        Route::post('/lock', [ActualIncomeController::class, 'lock'])->middleware('can:actual_income.manage')->name('lock');
        Route::delete('/lock', [ActualIncomeController::class, 'unlock'])->middleware('can:actual_income.manage')->name('unlock');
    });

    Route::get('/cra-gross-sales', [CraGrossSalesController::class, 'index'])->middleware('can:cra_gross_sales.view')->name('cra-gross-sales.index');

    Route::prefix('cvr-tracker')->name('cvr-tracker.')->middleware('can:cvr_tracker.view')->group(function () {
        Route::get('/', [CvrTrackerController::class, 'index'])->name('index');
        Route::post('/refresh', [CvrTrackerController::class, 'refresh'])->middleware('throttle:6,1')->name('refresh');
        Route::put('/orders/{orderId}', [CvrTrackerController::class, 'updateOrder'])->name('orders.update');
        Route::put('/days', [CvrTrackerController::class, 'updateDay'])->name('days.update');
    });

    // Customer Database eye button: hide or show customers' names and numbers (any customer list's viewer).
    Route::post('/customers/hide-details', CustomerPrivacyController::class)->name('customers.privacy');

    // High AOV CVR & VIP: CRAs see it without the rest of the Customer Database.
    Route::get('/customers/high-value', [HighValueCustomerController::class, 'index'])->middleware('can:customers.high_value.view')->name('customers.high-value');
    Route::get('/customers/high-value/{phoneKey}', [HighValueCustomerController::class, 'show'])->where('phoneKey', '[0-9]+')
        ->middleware('can:customers.high_value.view')->name('customers.high-value.show');
    Route::patch('/customers/high-value/{phoneKey}', [HighValueCustomerController::class, 'update'])->where('phoneKey', '[0-9]+')
        ->middleware('can:customers.high_value.edit')->name('customers.high-value.update');

    Route::prefix('customers')->name('customers.')->middleware('can:customers.view')->group(function () {
        Route::get('/', [CustomerDatabaseController::class, 'index'])->name('index');
        Route::get('/churn', [CustomerChurnController::class, 'index'])->name('churn');
        Route::get('/churn/{phoneKey}', [CustomerChurnController::class, 'history'])->where('phoneKey', '[0-9]+')->name('churn.history');
        Route::get('/{phoneKey}', [CustomerDatabaseController::class, 'show'])->where('phoneKey', '[0-9]+')->name('show');
        Route::post('/{phoneKey}/merge', [CustomerDatabaseController::class, 'merge'])->where('phoneKey', '[0-9]+')->middleware('can:customers.merge')->name('merge');
        Route::delete('/{phoneKey}/merge', [CustomerDatabaseController::class, 'separate'])->where('phoneKey', '[0-9]+')->middleware('can:customers.merge')->name('separate');
    });

    Route::prefix('crd-mc')->name('monthly-cost.')->middleware('can:monthly_cost.manage')->group(function () {
        Route::get('/', [MonthlyCostController::class, 'index'])->name('index');
        Route::post('/', [MonthlyCostController::class, 'store'])->name('store');
        Route::put('/settings', [MonthlyCostController::class, 'settings'])->name('settings');
        Route::patch('/{row}', [MonthlyCostController::class, 'update'])->name('update');
        Route::delete('/{row}', [MonthlyCostController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('settings')->name('settings.')->group(function () {
        Route::prefix('exclusive-lead-limits')->name('exclusive-lead-limits.')->middleware('can:exclusive_leads.limits')->group(function () {
            Route::post('/', [ExclusiveLeadLimitController::class, 'store'])->name('store');
            Route::delete('/{limit}', [ExclusiveLeadLimitController::class, 'destroy'])->name('destroy');
        });

        // Buddy accounts: managers set any CRA's, a CRA their own (ExclusiveFsaAccountController).
        Route::prefix('exclusive-leads')->name('exclusive-leads.')->middleware(['can:exclusive_leads.view', 'throttle:30,1'])->group(function () {
            Route::post('/{user}/fsa-accounts', [ExclusiveFsaAccountController::class, 'store'])->name('fsa-accounts.store');
            Route::delete('/fsa-accounts/{account}', [ExclusiveFsaAccountController::class, 'destroy'])->name('fsa-accounts.destroy');
            Route::put('/fsa-accounts/{account}/main', [ExclusiveFsaAccountController::class, 'main'])->name('fsa-accounts.main');
        });

        Route::prefix('exclusive-leads')->name('exclusive-leads.')->middleware('can:exclusive_leads.manage')->group(function () {
            Route::post('/move-all', [ExclusiveLeadSettingController::class, 'storeAll'])->name('store-all');
            Route::put('/{user}/tag', [ExclusiveLeadSettingController::class, 'tag'])->name('tag');
            Route::post('/{user}', [ExclusiveLeadSettingController::class, 'store'])->name('store');
            Route::delete('/{user}', [ExclusiveLeadSettingController::class, 'destroy'])->name('destroy');
        });

        // The first Settings tab this user may open.
        // The first Settings tab the user can open (App\Support\SettingsTabs).
        Route::get('/', function () {
            $landing = SettingsTabs::landingFor(request()->user());
            abort_if($landing === null, 403);

            return redirect()->route($landing);
        })->name('index');

        // Everyone with the Segmentation Tracker: their own spiels for its Spiels panel.
        Route::prefix('spiels')->name('spiels.')->middleware('can:segmentation.view')->group(function () {
            Route::get('/', [SpielController::class, 'index'])->name('index');
            Route::post('/', [SpielController::class, 'store'])->name('store');
            Route::put('/order', [SpielController::class, 'reorder'])->name('reorder');
            Route::put('/{spiel}', [SpielController::class, 'update'])->name('update');
            Route::delete('/{spiel}', [SpielController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('pancake-pages')->name('pancake-pages.')->middleware('can:pancake_pages.manage')->group(function () {
            Route::get('/', [PancakePageController::class, 'index'])->name('index');
            Route::post('/', [PancakePageController::class, 'store'])->name('store');
            Route::put('/groups', [PancakePageController::class, 'saveGroups'])->name('groups');
            Route::patch('/{page}', [PancakePageController::class, 'update'])->name('update');
            Route::delete('/{page}', [PancakePageController::class, 'destroy'])->name('destroy');
            Route::post('/{page}/test', [PancakePageController::class, 'test'])->name('test');
        });

        Route::prefix('pancake-accounts')->name('pancake-accounts.')->middleware('can:pancake_accounts.manage')->group(function () {
            Route::get('/', [PancakeAccountController::class, 'index'])->name('index');
            Route::put('/', [PancakeAccountController::class, 'update'])->name('update');
            Route::put('/aliases', [PancakeAccountController::class, 'updateAliases'])->name('aliases');
        });

        Route::prefix('sales-goals')->name('sales-goals.')->middleware('can:sales_goals.manage')->group(function () {
            Route::get('/', [SalesGoalController::class, 'index'])->name('index');
            Route::put('/', [SalesGoalController::class, 'update'])->name('update');
        });

        Route::prefix('working-date')->name('working-date.')->middleware('can:sales_goals.manage')->group(function () {
            Route::get('/', [WorkingDateController::class, 'index'])->name('index');
            Route::put('/', [WorkingDateController::class, 'update'])->name('update');
        });

        Route::prefix('segmentation-tracker')->name('segmentation-options.')->middleware('can:segmentation_options.manage')->group(function () {
            Route::get('/', [SegmentationOptionController::class, 'index'])->name('index');
            Route::put('/cold-attempts', [SegmentationOptionController::class, 'updateColdAttempts'])->name('cold-attempts');
            Route::put('/{list}', [SegmentationOptionController::class, 'update'])->where('list', '[a-z_]+')->name('update');
        });

        Route::prefix('niches')->name('niches.')->middleware('can:niches.manage')->group(function () {
            Route::get('/', [NicheController::class, 'index'])->name('index');
            Route::post('/', [NicheController::class, 'store'])->name('store');
            Route::put('/{niche}', [NicheController::class, 'update'])->name('update');
            Route::delete('/{niche}', [NicheController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('daily-is')->name('daily-is.')->middleware('can:daily_is_products.manage')->group(function () {
            Route::get('/', [DailyIsSettingController::class, 'index'])->name('index');
            Route::put('/', [DailyIsSettingController::class, 'update'])->name('update');
        });

        Route::prefix('customer-details')->name('customer-details.')->middleware('can:customers.details.manage')->group(function () {
            Route::get('/', [CustomerDetailsSettingController::class, 'index'])->name('index');
            Route::put('/', [CustomerDetailsSettingController::class, 'update'])->name('update');
        });

        Route::prefix('call-recordings')->name('call-recordings.')->middleware('can:call_recordings.manage')->group(function () {
            Route::get('/', [CallRecordingSettingController::class, 'index'])->name('index');
            Route::get('/drive/connect', [CallRecordingSettingController::class, 'connect'])->name('drive-connect');
            Route::get('/drive/callback', [CallRecordingSettingController::class, 'callback'])->name('drive-callback');
            Route::post('/tokens/{user}', [CallRecordingSettingController::class, 'issueToken'])->name('token');
            Route::put('/phones/{user}', [CallRecordingSettingController::class, 'updatePhone'])->name('phone');
            Route::put('/phones/{user}/shared', [CallRecordingSettingController::class, 'updateSharedPhone'])->name('shared-phone');
        });

        Route::prefix('sms-reminders')->name('sms-reminders.')->middleware('can:sms_reminders.manage')->group(function () {
            Route::get('/', [SmsReminderSettingController::class, 'index'])->name('index');
            Route::put('/', [SmsReminderSettingController::class, 'update'])->name('update');
            Route::post('/test', [SmsReminderSettingController::class, 'test'])->middleware('throttle:10,1')->name('test');
            Route::patch('/phones/{user}', [SmsReminderSettingController::class, 'ready'])->name('ready');
            Route::patch('/phones/{user}/pause', [SmsReminderSettingController::class, 'pause'])->name('pause');
            Route::put('/schedules/{user}', [SmsReminderSettingController::class, 'schedule'])->name('schedule');
            Route::put('/ai', [SmsAiController::class, 'settings'])->middleware('can:sms_ai.manage')->name('ai');
            Route::put('/shifts', [SmsAiController::class, 'shifts'])->middleware('can:sms_ai.manage')->name('shifts');
            // AI conversation flow: texts, order format, delivery days, follow-ups and routes, saved to a draft then published.
            Route::prefix('ai-flow')->name('ai-flow.')->middleware('can:sms_ai.manage')->group(function () {
                Route::get('/', [SmsAiFlowController::class, 'index'])->name('index');
                Route::put('/', [SmsAiFlowController::class, 'update'])->name('update');
                Route::post('/publish', [SmsAiFlowController::class, 'publish'])->name('publish');
                Route::delete('/draft', [SmsAiFlowController::class, 'discard'])->name('discard');
                Route::post('/versions/{version}/restore', [SmsAiFlowController::class, 'restore'])->name('restore');
            });
        });

        Route::prefix('product-qty')->name('product-qty.')->middleware('can:product_qty.manage')->group(function () {
            Route::get('/', [ProductQtyDisplayController::class, 'index'])->name('index');
            Route::patch('/{user}', [ProductQtyDisplayController::class, 'update'])->name('update');
        });

        Route::prefix('api-keys')->name('api-keys.')->middleware('can:api_keys.manage')->group(function () {
            Route::get('/', [ApiKeyController::class, 'index'])->name('index');
            Route::post('/', [ApiKeyController::class, 'store'])->name('store');
            Route::delete('/{apiKey}', [ApiKeyController::class, 'destroy'])->name('destroy');
        });

        Route::prefix('connections')->name('connections.')->middleware('can:connections.check')->group(function () {
            Route::get('/', [ConnectionCheckController::class, 'index'])->name('index');
            Route::post('/', [ConnectionCheckController::class, 'run'])->name('run');
        });

        Route::prefix('testing-products')->name('product-stage.')->group(function () {
            Route::get('/', [ProductStageController::class, 'index'])->middleware('can:product_consumption.view')->name('index');
            Route::put('/', [ProductStageController::class, 'update'])->middleware('can:product_stage.manage')->name('update');
        });

        Route::prefix('age-bracket')->name('age-bracket.')->group(function () {
            Route::get('/', [AgeBracketController::class, 'index'])->middleware('can:product_consumption.view')->name('index');
            Route::put('/', [AgeBracketController::class, 'update'])->middleware('can:product_consumption.manage')->name('update');
        });

        Route::prefix('product-consumption')->name('product-consumption.')->group(function () {
            Route::get('/', [ProductConsumptionController::class, 'index'])->middleware('can:product_consumption.view')->name('index');
            Route::patch('/{product}/srp', [ProductConsumptionController::class, 'updateSrp'])->middleware('can:product_consumption.srp')->name('srp');

            // product_consumption.manage for every product, product_consumption.tsd for TSD upsell products (checked in the controller).
            Route::middleware('can:product_consumption.view')->group(function () {
                Route::post('/', [ProductConsumptionController::class, 'store'])->name('store');
                Route::patch('/{product}', [ProductConsumptionController::class, 'update'])->name('update');
                Route::delete('/{product}', [ProductConsumptionController::class, 'destroy'])->name('destroy');
            });
        });
    });
});
