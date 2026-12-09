<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\SmsAiFlowVersion;
use App\Services\LeadGenerator;
use App\Support\SmsAiFlowCanvas;
use App\Support\SmsAiFlowSettings;
use App\Support\SmsAiSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings → SMS Reminders → AI conversation flow (sms_ai.manage): supervisors edit the AI's texts, the order
 * confirmation format, delivery days, quiet mid-order follow-ups, where each reply goes and the conditions on promos.
 * Every save goes to the draft; Publish makes it live for the AI's next reply; History restores an old version to the
 * draft.
 */
class SmsAiFlowController extends Controller
{
    private const PARTS = ['texts', 'quiet_text', 'quiet_add', 'quiet_delete', 'quiet_timing', 'quiet_end', 'replies', 'changes', 'follow_up_days', 'nudge', 'promo_rules', 'format', 'areas'];

    public function index(): View
    {
        $draft = SmsAiFlowSettings::draft();
        $live = SmsAiFlowSettings::live();
        $provinces = collect($draft['areas'])->pluck('provinces')->flatten()
            ->merge(collect(SmsAiFlowSettings::defaults()['areas'])->pluck('provinces')->flatten())->unique()->sort()->values();

        return view('settings.sms-ai-flow', [
            'flow' => $draft,
            'defaults' => SmsAiFlowSettings::defaults(),
            'canvas' => new SmsAiFlowCanvas($draft),
            'hasDraft' => SmsAiFlowSettings::hasDraft(),
            'changes' => SmsAiFlowSettings::changes($live, $draft),
            'checks' => SmsAiFlowSettings::checks($draft),
            'versions' => SmsAiFlowVersion::with('user')->whereNotNull('number')->orderByDesc('number')->limit(30)->get(),
            'draftRow' => SmsAiFlowVersion::with('user')->whereNull('number')->first(),
            'cras' => LeadGenerator::cras(),
            'products' => Product::crd()->orderBy('name')->get(['id', 'name']),
            'provinces' => $provinces,
            'trackers' => ['exclusive' => SmsAiSettings::trackerOn(SmsAiSettings::EXCLUSIVE), 'segmentation' => SmsAiSettings::trackerOn(SmsAiSettings::SEGMENTATION)],
        ]);
    }

    /**
     * Save one edit to the draft.
     */
    public function update(Request $request): RedirectResponse
    {
        $request->validate(['part' => ['required', Rule::in(self::PARTS)], 'step' => ['nullable', 'string', 'max:40']]);
        $flow = SmsAiFlowSettings::draft();
        $stages = array_keys(SmsAiFlowSettings::QUIET_PATHS);

        switch ($request->input('part')) {
            case 'texts':
                $data = $request->validate(['texts' => ['required', 'array'], 'texts.*' => ['required', 'string', 'max:480']]);
                $flow['texts'] = array_replace($flow['texts'], array_intersect_key($data['texts'], SmsAiFlowSettings::TEXTS));
                break;

            case 'quiet_text':
                $data = $request->validate(['stage' => ['required', Rule::in($stages)], 'index' => ['required', 'integer', 'min:0', 'max:2'],
                    'body' => ['required', 'string', 'max:480']]);
                abort_unless(isset($flow['quiet']['paths'][$data['stage']][$data['index']]), 404);
                $flow['quiet']['paths'][$data['stage']][$data['index']] = $data['body'];
                $this->timing($request, $flow);
                break;

            case 'quiet_timing':
                $this->timing($request, $flow);
                break;

            case 'quiet_add':
                $data = $request->validate(['stage' => ['required', Rule::in($stages)]]);
                $path = $flow['quiet']['paths'][$data['stage']];
                if (count($path) >= SmsAiFlowSettings::MAX_FOLLOW_UPS) {
                    return back()->withErrors(['part' => 'Up to '.SmsAiFlowSettings::MAX_FOLLOW_UPS.' follow-ups a path.']);
                }
                $path[] = count($path) === 0 ? 'Hello po {first_name}, follow up ko lang po ang order ninyo. - {cra_name}'
                    : 'Hi {first_name}! Last follow-up ko na po ito. Reply lang po kung itutuloy ninyo ang order. - {cra_name}';
                $flow['quiet']['paths'][$data['stage']] = $path;
                $request->merge(['step' => "q.{$data['stage']}.".(count($path) - 1)]);
                break;

            case 'quiet_delete':
                $data = $request->validate(['stage' => ['required', Rule::in($stages)], 'index' => ['required', 'integer', 'min:0', 'max:2']]);
                $path = $flow['quiet']['paths'][$data['stage']];
                unset($path[$data['index']]);
                $flow['quiet']['paths'][$data['stage']] = array_values($path);
                $request->merge(['step' => null]);
                break;

            case 'quiet_end':
                $data = $request->validate(['end' => ['required', Rule::in(array_keys(SmsAiFlowSettings::QUIET_ENDS))], 'end_days' => ['required', 'integer', 'min:1', 'max:60'],
                    'end_note' => ['required', 'string', 'max:120']]);
                $flow['quiet'] = [...$flow['quiet'], 'end' => $data['end'], 'end_days' => (int) $data['end_days'], 'end_note' => $data['end_note']];
                break;

            case 'replies':
                $request->validate(['replies' => ['array'], 'replies.*' => ['boolean']]);
                foreach (array_keys(SmsAiFlowSettings::REPLIES) as $key) {
                    $flow['replies'][$key] = $request->boolean("replies.{$key}");
                }
                break;

            case 'changes':
                $data = $request->validate(['changes' => ['required', 'integer', 'min:0', 'max:5']]);
                $flow['changes'] = (int) $data['changes'];
                break;

            case 'follow_up_days':
                $data = $request->validate(['kind' => ['required', Rule::in(['no', 'later'])], 'days' => ['required', 'integer', 'min:1', 'max:60']]);
                $flow['follow_up_days'][$data['kind']] = (int) $data['days'];
                break;

            case 'nudge':
                $data = $request->validate(['at' => ['required', 'date_format:H:i']]);
                $flow['nudge'] = ['on' => $request->boolean('on'), 'at' => $data['at']];
                break;

            case 'promo_rules':
                $data = $request->validate([
                    'match' => ['required', Rule::in(['all', 'any'])],
                    'rules' => ['array', 'max:8'],
                    'rules.*.field' => ['required', Rule::in(array_keys(SmsAiFlowSettings::CONDITIONS))],
                    'rules.*.op' => ['required', Rule::in(['is', 'is_not', 'before', 'after'])],
                    'rules.*.value' => ['required', 'string', 'max:40'],
                ], [], ['rules.*.value' => 'condition value']);
                $flow['promo_rules'] = ['match' => $data['match'], 'rules' => collect($data['rules'] ?? [])->map(fn (array $rule) => [
                    'field' => $rule['field'],
                    'op' => array_key_exists($rule['op'], SmsAiFlowSettings::CONDITIONS[$rule['field']][1]) ? $rule['op'] : array_key_first(SmsAiFlowSettings::CONDITIONS[$rule['field']][1]),
                    'value' => $rule['value'],
                ])->values()->all()];
                break;

            case 'format':
                $data = $request->validate([
                    'title' => ['nullable', 'string', 'max:60'],
                    'lines' => ['required', 'array', 'max:12'],
                    'lines.*.key' => ['required', 'string', 'max:20'],
                    'lines.*.label' => ['required', 'string', 'max:40'],
                    'lines.*.text' => ['nullable', 'string', 'max:160'],
                    'delivery_label' => ['required', 'string', 'max:40'],
                    'closing' => ['nullable', 'string', 'max:200'],
                    'texts.total_promo' => ['required', 'string', 'max:120'],
                    'texts.total_no_promo' => ['required', 'string', 'max:160'],
                    'texts.delivery_days' => ['required', 'string', 'max:120'],
                ], [], ['lines.*.label' => 'line label', 'lines.*.text' => 'line text']);
                $known = collect(SmsAiFlowSettings::defaults()['confirmation']['lines'])->pluck('key')->all();
                $lines = [];
                foreach ($data['lines'] as $index => $line) {
                    $custom = ! in_array($line['key'], $known, true);
                    $lines[] = ['key' => $custom ? 'custom_'.($index + 1) : $line['key'], 'label' => $line['label'], 'on' => $request->boolean("lines.{$index}.on"),
                        ...($custom ? ['text' => (string) ($line['text'] ?? '')] : [])];
                }
                $flow['confirmation'] = ['title' => (string) ($data['title'] ?? ''), 'lines' => $lines, 'delivery_label' => $data['delivery_label'],
                    'delivery_on' => $request->boolean('delivery_on'), 'closing' => (string) ($data['closing'] ?? '')];
                $flow['texts'] = array_replace($flow['texts'], $data['texts']);
                break;

            case 'areas':
                $data = $request->validate([
                    'areas' => ['required', 'array', 'max:12'],
                    'areas.*.key' => ['nullable', 'string', 'max:40'],
                    'areas.*.label' => ['required', 'string', 'max:40'],
                    'areas.*.min' => ['required', 'integer', 'min:1', 'max:60'],
                    'areas.*.max' => ['required', 'integer', 'min:1', 'max:60', 'gte:areas.*.min'],
                    'areas.*.provinces' => ['nullable', 'string', 'max:4000'],
                    'unknown_min' => ['required', 'integer', 'min:1', 'max:60'],
                    'unknown_max' => ['required', 'integer', 'min:1', 'max:60', 'gte:unknown_min'],
                ], ['areas.*.max.gte' => 'An area’s maximum days can’t be below its minimum.'], ['areas.*.label' => 'area name']);
                $taken = [];
                $areas = [];
                foreach ($data['areas'] as $area) {
                    $key = $area['key'] ?: 'area_'.Str::slug($area['label'], '_').'_'.Str::lower(Str::random(4));
                    $provinces = $key === SmsAiFlowSettings::REST_AREA ? [] : collect(explode(',', (string) ($area['provinces'] ?? '')))
                        ->map(fn (string $province) => SmsAiFlowSettings::normalizeProvince($province))
                        ->filter(fn (string $province) => $province !== '' && ! isset($taken[$province]))->unique()->values()->all();
                    foreach ($provinces as $province) {
                        $taken[$province] = true;
                    }
                    $areas[] = ['key' => $key, 'label' => $area['label'], 'min' => (int) $area['min'], 'max' => (int) $area['max'], 'provinces' => $provinces];
                }
                if (! collect($areas)->contains('key', SmsAiFlowSettings::REST_AREA)) {
                    return back()->withErrors(['areas' => 'NCR / Luzon (every other province) can’t be removed.']);
                }
                $flow['areas'] = $areas;
                $flow['unknown_days'] = [(int) $data['unknown_min'], (int) $data['unknown_max']];
                break;
        }

        SmsAiFlowSettings::saveDraft($flow, $request->user());

        return redirect()->route('settings.sms-reminders.ai-flow.index', array_filter(['step' => $request->input('step')]))
            ->with('status', 'Saved to the draft. Publish to make it live.');
    }

    public function publish(Request $request): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:250']]);
        if (! SmsAiFlowSettings::hasDraft()) {
            return back()->withErrors(['publish' => 'Nothing to publish: the draft is the same as the live flow.']);
        }

        $version = SmsAiFlowSettings::publish($data['note'] ?? null, $request->user());

        return redirect()->route('settings.sms-reminders.ai-flow.index')->with('status', "Version {$version->number} is live. The AI uses it from its next reply.");
    }

    public function discard(): RedirectResponse
    {
        SmsAiFlowSettings::discardDraft();

        return redirect()->route('settings.sms-reminders.ai-flow.index')->with('status', 'Draft discarded: back to the live flow.');
    }

    public function restore(Request $request, SmsAiFlowVersion $version): RedirectResponse
    {
        abort_if($version->number === null, 404);
        SmsAiFlowSettings::restore($version, $request->user());

        return redirect()->route('settings.sms-reminders.ai-flow.index')->with('status', "Version {$version->number} is in the draft. Publish it to go live.");
    }

    /**
     * Follow-up timing on a quiet path: follow-up 1 after N minutes or hours, later ones the next day from an hour.
     *
     * @param  array<string, mixed>  $flow
     */
    private function timing(Request $request, array &$flow): void
    {
        $data = $request->validate([
            'wait' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'unit' => ['sometimes', Rule::in(['minutes', 'hours'])],
            'later_at' => ['sometimes', 'date_format:H:i'],
        ]);
        if (isset($data['wait'])) {
            $flow['quiet']['first_after_minutes'] = (int) $data['wait'] * (($data['unit'] ?? 'minutes') === 'hours' ? 60 : 1);
        }
        if (isset($data['later_at'])) {
            $flow['quiet']['later_at'] = $data['later_at'];
        }
    }
}
