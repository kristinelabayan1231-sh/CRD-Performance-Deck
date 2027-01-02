<?php

namespace App\Http\Controllers;

use App\Models\PancakeShortcut;
use App\Models\User;
use App\Support\PowerTextImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Pancake Chats → Shortcuts: "/" saved replies. Team shortcuts are edited by supervisors (pancake_chats.team_shortcuts),
 * everyone edits their own; their own wins over a Team one with the same keyword. Power Text's export can be pasted
 * in to bring a CRA's hotkeys over. The AI agent doesn't use them yet.
 */
class PancakeShortcutController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $tab = $request->query('tab') === 'team' ? 'team' : 'mine';
        $search = trim((string) $request->query('q', ''));

        $query = $tab === 'team' ? PancakeShortcut::team() : PancakeShortcut::ownedBy($user);

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(fn ($inner) => $inner->where('keyword', 'like', $like)->orWhereRaw('LOWER(text) LIKE ?', [$like]));
        }

        return view('pancake-shortcuts.index', [
            'tab' => $tab,
            'search' => $search,
            'shortcuts' => $query->with('editor:id,name')->orderBy('keyword')->get(),
            'counts' => [
                'mine' => PancakeShortcut::ownedBy($user)->count(),
                'team' => PancakeShortcut::team()->count(),
            ],
            'canEditTeam' => $user->can('pancake_chats.team_shortcuts'),
            'teamKeywords' => $tab === 'mine' ? PancakeShortcut::team()->pluck('keyword')->flip()->all() : [],
        ]);
    }

    /** What the "/" picker offers this person: their own and the Team's, their own winning. */
    public function list(Request $request): JsonResponse
    {
        return response()->json(['shortcuts' => PancakeShortcut::usableBy($request->user())]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $team = $request->input('scope') === 'team';
        $this->authorizeScope($user, $team);
        $data = $this->validated($request, $team ? null : $user->id);

        PancakeShortcut::create([...$data, 'user_id' => $team ? null : $user->id, 'updated_by' => $user->id]);

        return $this->back($team, "/{$data['keyword']} saved.");
    }

    public function update(Request $request, PancakeShortcut $pancakeShortcut): RedirectResponse
    {
        $user = $request->user();
        $this->authorizeShortcut($user, $pancakeShortcut);
        $data = $this->validated($request, $pancakeShortcut->user_id, $pancakeShortcut->id);

        $pancakeShortcut->update([...$data, 'updated_by' => $user->id]);

        return $this->back($pancakeShortcut->isTeam(), "/{$data['keyword']} saved.");
    }

    public function destroy(Request $request, PancakeShortcut $pancakeShortcut): RedirectResponse
    {
        $this->authorizeShortcut($request->user(), $pancakeShortcut);
        $pancakeShortcut->delete();

        return $this->back($pancakeShortcut->isTeam(), "/{$pancakeShortcut->keyword} deleted.");
    }

    /** Power Text's Import / Export text pasted in: new keywords are added, existing ones kept or replaced. */
    public function import(Request $request): RedirectResponse
    {
        $user = $request->user();
        $team = $request->input('scope') === 'team';
        $this->authorizeScope($user, $team);
        $request->validate([
            'pasted' => ['required', 'string', 'max:500000'],
            'existing' => ['required', Rule::in(['keep', 'replace'])],
        ]);

        $parsed = PowerTextImport::parse($request->string('pasted')->toString());

        if ($parsed['error'] !== null) {
            throw ValidationException::withMessages(['pasted' => $parsed['error']]);
        }

        $ownerId = $team ? null : $user->id;
        $existing = ($team ? PancakeShortcut::team() : PancakeShortcut::ownedBy($user))->get()->keyBy('keyword');
        $added = $replaced = $kept = 0;

        foreach ($parsed['shortcuts'] as $row) {
            $current = $existing->get($row['keyword']);

            if ($current === null) {
                PancakeShortcut::create([...$row, 'user_id' => $ownerId, 'updated_by' => $user->id]);
                $added++;
            } elseif ($request->input('existing') === 'replace' && $current->text !== $row['text']) {
                $current->update(['text' => $row['text'], 'updated_by' => $user->id]);
                $replaced++;
            } else {
                $kept++;
            }
        }

        $message = "Power Text: {$added} added, {$replaced} replaced, {$kept} already here.";

        if ($parsed['skipped'] !== []) {
            $message .= ' Skipped (shortcut with spaces or symbols, or no text): '.implode(', ', array_slice($parsed['skipped'], 0, 10)).(count($parsed['skipped']) > 10 ? '…' : '').'.';
        }

        return $this->back($team, $message);
    }

    /**
     * @return array{keyword: string, text: string}
     */
    private function validated(Request $request, ?int $ownerId, ?int $ignoreId = null): array
    {
        $request->merge(['keyword' => PancakeShortcut::normalizeKeyword((string) $request->input('keyword'))]);

        return $request->validate([
            'keyword' => [
                'required', 'regex:'.PancakeShortcut::KEYWORD_PATTERN,
                Rule::unique('pancake_shortcuts', 'keyword')->ignore($ignoreId)
                    ->where(fn ($query) => $ownerId === null ? $query->whereNull('user_id') : $query->where('user_id', $ownerId)),
            ],
            'text' => ['required', 'string', 'max:5000'],
        ], [
            'keyword.regex' => 'A shortcut is one word: letters, numbers, - or _ (no spaces).',
            'keyword.unique' => 'That shortcut already exists here. Edit it instead.',
        ]);
    }

    private function authorizeScope(User $user, bool $team): void
    {
        abort_if($team && ! $user->can('pancake_chats.team_shortcuts'), 403);
    }

    private function authorizeShortcut(User $user, PancakeShortcut $shortcut): void
    {
        abort_unless($shortcut->isTeam() ? $user->can('pancake_chats.team_shortcuts') : $shortcut->user_id === $user->id, 403);
    }

    private function back(bool $team, string $message): RedirectResponse
    {
        return redirect()->route('pancake-chats.shortcuts.index', $team ? ['tab' => 'team'] : [])->with('status', $message);
    }
}
