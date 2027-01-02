<?php

namespace App\Http\Controllers;

use App\Models\PancakePage;
use App\Models\PancakeShortcut;
use App\Services\PancakeInbox;
use App\Support\PancakeAiRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Pancake Chats → Settings: Pages (each page's AI agent mode: Off, Drafts only, Live), Shortcuts (which Team "/"
 * shortcuts the AI may send and when) and Rules. Everyone in Pancake Chats can look; pancake_chats.ai_manage saves.
 * The AI agent isn't connected yet: these take effect once it is.
 */
class PancakeChatSettingsController extends Controller
{
    public function pages(PancakeInbox $inbox): View
    {
        $failed = array_flip($inbox->failedPages());

        return view('pancake-settings.pages', [
            'pages' => PancakePage::active()->orderBy('name')->get(['id', 'page_id', 'name', 'access_token', 'ai_mode'])
                ->map(fn (PancakePage $page) => ['page' => $page, 'connected' => filled($page->access_token) && ! isset($failed[$page->name])]),
            'canManage' => request()->user()->can('pancake_chats.ai_manage'),
        ]);
    }

    public function savePages(Request $request): RedirectResponse
    {
        $pageIds = PancakePage::active()->pluck('page_id')->all();
        $data = $request->validate([
            'modes' => ['required', 'array'],
            'modes.*' => [Rule::in(array_keys(PancakePage::AI_MODES))],
        ]);

        foreach (array_intersect_key($data['modes'], array_flip($pageIds)) as $pageId => $mode) {
            PancakePage::where('page_id', $pageId)->update(['ai_mode' => $mode]);
        }

        return redirect()->route('pancake-chats.settings.pages')->with('status', 'Pages saved.');
    }

    public function shortcuts(): View
    {
        return view('pancake-settings.shortcuts', [
            'shortcuts' => PancakeShortcut::team()->orderByDesc('ai_allowed')->orderBy('keyword')->get(),
            'canManage' => request()->user()->can('pancake_chats.ai_manage'),
        ]);
    }

    public function saveShortcuts(Request $request): RedirectResponse
    {
        $request->validate([
            'ai' => ['array'],
            'when' => ['array'],
            'when.*' => ['nullable', 'string', 'max:255'],
        ]);
        $allowed = array_map('intval', array_keys(array_filter((array) $request->input('ai'))));
        $when = (array) $request->input('when');

        PancakeShortcut::team()->get()->each(function (PancakeShortcut $shortcut) use ($allowed, $when, $request) {
            $values = ['ai_allowed' => in_array($shortcut->id, $allowed, true), 'ai_when' => array_key_exists($shortcut->id, $when) ? ($when[$shortcut->id] ?: null) : $shortcut->ai_when];

            if ($values['ai_allowed'] !== $shortcut->ai_allowed || $values['ai_when'] !== $shortcut->ai_when) {
                $shortcut->update([...$values, 'updated_by' => $request->user()->id]);
            }
        });

        return redirect()->route('pancake-chats.settings.shortcuts')->with('status', 'Shortcuts saved.');
    }

    public function rules(): View
    {
        return view('pancake-settings.rules', [
            'rules' => PancakeAiRules::get(),
            'teamKeywords' => PancakeShortcut::team()->orderBy('keyword')->pluck('keyword'),
            'canManage' => request()->user()->can('pancake_chats.ai_manage'),
        ]);
    }

    public function saveRules(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'interest_words' => ['array', 'max:60'],
            'interest_words.*' => ['nullable', 'string', 'max:40'],
            'vague_words' => ['array', 'max:60'],
            'vague_words.*' => ['nullable', 'string', 'max:40'],
            'flow' => ['required', 'array'],
            'flow.*' => ['nullable', 'string', 'max:40'],
            'buyer_type_min' => ['required', 'integer', 'between:0,1000000'],
            'hours' => ['required', Rule::in(array_keys(PancakeAiRules::HOURS))],
            'daily_limit' => ['required', 'integer', 'between:1,2000'],
        ]);

        $clean = fn (array $words) => array_values(array_unique(array_filter(array_map(fn ($word) => trim((string) $word), $words), 'strlen')));

        PancakeAiRules::save([
            'interest_words' => $clean($data['interest_words'] ?? []),
            'vague_words' => $clean($data['vague_words'] ?? []),
            'ask_second_number' => $request->boolean('ask_second_number'),
            'check_waybill' => $request->boolean('check_waybill'),
            'flow' => collect(PancakeAiRules::FLOW)->mapWithKeys(fn ($step, string $key) => [$key => PancakeShortcut::normalizeKeyword((string) ($data['flow'][$key] ?? ''))])->all(),
            'buyer_type_ask' => $request->boolean('buyer_type_ask'),
            'buyer_type_min' => (int) $data['buyer_type_min'],
            'hours' => $data['hours'],
            'daily_limit' => (int) $data['daily_limit'],
        ], $request->user());

        return redirect()->route('pancake-chats.settings.rules')->with('status', 'Rules saved.');
    }
}
