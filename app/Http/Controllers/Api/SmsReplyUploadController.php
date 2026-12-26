<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerLink;
use App\Models\DoNotText;
use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\LeadGenerator;
use App\Services\RestockReminders;
use App\Services\SmsAiAgent;
use App\Services\SmsReplyFollowUps;
use App\Services\SmsSender;
use App\Services\SmsSurveys;
use App\Support\SmsReplyReader;
use App\Support\WorkingDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/sms-replies from a CRA's phone (MacroDroid "Forward replies" macro, on every text received): the sender's
 * number and the text, with the phone's upload token (Settings → Call Recordings) as the Bearer token. Texts from
 * numbers with no restock text are ignored, so personal texts never reach the app. STOP puts the number on the
 * do-not-text list, takes it off any text still to go, and gets one confirmation (with the AI agent on: one question
 * why, SmsAiAgent::askWhyOnStop). Other replies are read
 * (SmsReplyReader) and change the customer's automatic follow-ups (SmsReplyFollowUps): already ordered or not
 * interested stops them, still has stock or later moves the next one. When the CRA's AI follow-up agent is on
 * (SmsAiAgent), Claude reads and answers the reply instead, right after this response; if it can't, the rules apply.
 */
class SmsReplyUploadController extends Controller
{
    public function __invoke(Request $request, SmsSender $sender, RestockReminders $reminders, SmsReplyFollowUps $followUps, SmsAiAgent $agent): JsonResponse
    {
        $phoneOwner = User::findByRecordingToken($request->bearerToken());

        if (! $phoneOwner) {
            return response()->json(['message' => 'Unknown or missing upload token.'], 401);
        }

        $data = $request->validate([
            'number' => ['required', 'string', 'max:40'],
            'message' => ['required', 'string', 'max:2000'],
        ]);
        $phoneKey = CustomerLink::primaryFor(LeadGenerator::normalizePhone($data['number']));
        // The latest restock text sent to the number, or follow-up typed by hand to it.
        $reminder = RestockReminder::where('phone_key', $phoneKey)
            ->where(fn ($query) => $query->where('status', RestockReminder::SENT)->orWhereHas('manualMessages'))
            ->latest('id')->first();

        ['kind' => $kind, 'follow_up_on' => $followUpOn, 'pieces_left' => $piecesLeft] = SmsReplyReader::read($data['message'], WorkingDate::realToday());

        if (! $reminder) {
            // A reply to a test text (Settings → SMS Reminders) within a day is saved too, so the setup can be checked;
            // a test STOP doesn't opt the tester's number out.
            $testCra = SmsReply::testCraFor($phoneKey);

            if (! $testCra) {
                return response()->json(['message' => 'Not a reply to a restock text or a test text; ignored.'], 202);
            }

            SmsReply::create(['user_id' => $testCra, 'phone_key' => $phoneKey, 'phone_number' => $data['number'],
                'body' => $data['message'], 'kind' => $kind, 'received_at' => now()]);

            return response()->json(['message' => 'Test reply saved.', 'kind' => $kind], 201);
        }

        // "May 3 bottle pa": texted again when those run out.
        if ($piecesLeft && ! $followUpOn) {
            $productId = $reminder->coveredItems()[0]['product_id'] ?? $reminder->product_id;
            $followUpOn = SmsReplyFollowUps::stockDay($piecesLeft, Product::whereKey($productId)->value('consumption_days'), WorkingDate::realToday());
        }

        $reply = SmsReply::create([
            'user_id' => $reminder->user_id ?? $phoneOwner->id,
            'restock_reminder_id' => $reminder->id,
            'phone_key' => $phoneKey,
            'phone_number' => $data['number'],
            'body' => $data['message'],
            'kind' => $kind,
            'follow_up_on' => $followUpOn?->toDateString(),
            'received_at' => now(),
        ]);
        if ($agent->handles($reply)) {
            $replyId = $reply->id;
            dispatch(fn () => app(SmsAiAgent::class)->answer(SmsReply::findOrFail($replyId)))->afterResponse();
        } else {
            $followUps->apply($reply);
        }

        if ($kind === SmsReply::STOP && ! DoNotText::has($phoneKey)) {
            DoNotText::create(['phone_key' => $phoneKey, 'reason' => 'Replied '.strtoupper(trim($data['message']))]);
            SmsSurveys::cancelFor($phoneKey);
            RestockReminder::where('phone_key', $phoneKey)->changeable()
                ->update(['status' => RestockReminder::SKIPPED, 'error' => 'Opted out']);
            // With the AI agent on: one text asking why (some still have stock); else the plain confirmation.
            if ($agent->asksWhyOnStop($reply)) {
                $agent->askWhyOnStop($reply);
            } else {
                $sender->send($phoneOwner, $data['number'], $reminders->fill(config('sms_reminders.stop_confirmation'), $reminder, $phoneOwner, false));
                $reply->update(['handled_at' => now()]);
            }
        }

        return response()->json(['message' => 'Reply saved.', 'kind' => $kind], 201);
    }
}
