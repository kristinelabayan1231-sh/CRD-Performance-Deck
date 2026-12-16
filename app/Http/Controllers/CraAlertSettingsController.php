<?php

namespace App\Http\Controllers;

use App\Support\CraAlerts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Sound alerts (top bar bell → Sound settings): each user saves their own, so they follow them to any PC.
 */
class CraAlertSettingsController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sound' => ['required', 'boolean'],
            'kinds' => ['required', 'array'],
            'kinds.*' => ['boolean'],
            'volume' => ['required', 'integer', 'between:0,100'],
            'repeat' => ['required', 'integer', Rule::in(CraAlerts::REPEATS)],
            'windows' => ['required', 'boolean'],
            'team' => ['sometimes', 'boolean'],
        ]);

        $kinds = [];
        foreach (CraAlerts::KINDS as $kind) {
            $kinds[$kind] = (bool) ($data['kinds'][$kind] ?? false);
        }

        $request->user()->update(['alert_settings' => [
            'sound' => (bool) $data['sound'],
            'kinds' => $kinds,
            'volume' => (int) $data['volume'],
            'repeat' => (int) $data['repeat'],
            'windows' => (bool) $data['windows'],
            'team' => $request->user()->can('sms_reminders.view_all') && ($data['team'] ?? false),
        ]]);

        return response()->json(['settings' => CraAlerts::settingsFor($request->user()->fresh())]);
    }
}
