<?php

namespace App\Http\Controllers;

use App\Models\PancakeInboxChat;
use App\Models\PancakePage;
use App\Models\PancakeReadyOrder;
use App\Services\LeadChat;
use App\Services\PancakeCustomerPanel;
use App\Services\PancakeInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * Pancake Chats → Inbox (read only for now): every active page's chats with customers who have a phone number and a
 * delivered order, newest first (PancakeInbox). The list opens from our database; the page asks sync() every 30
 * seconds while it is open. A chat's latest messages and the customer's orders and waybills are loaded when it is
 * opened. Replies are still sent in Pancake (Reply in Pancake).
 */
class PancakeInboxController extends Controller
{
    public function index(Request $request, PancakeInbox $inbox): View
    {
        $filters = $this->filters($request);

        return view('pancake-inbox.index', [
            'filters' => $filters,
            'rows' => $inbox->rows($filters),
            'unread' => $inbox->unreadCount($filters),
            'readyCount' => PancakeReadyOrder::open()->count(),
            'pages' => PancakePage::active()->orderBy('name')->get(['page_id', 'name']),
            'pageNames' => $this->pageNames(),
            'failed' => $inbox->failedPages(),
            'syncedAt' => $inbox->syncedAt(),
            'open' => $request->integer('c') ?: null,
        ]);
    }

    /**
     * The list alone, for the page to swap in after a sync or a filter change.
     */
    public function rows(Request $request, PancakeInbox $inbox): View
    {
        $filters = $this->filters($request);

        return view('pancake-inbox._rows', [
            'filters' => $filters,
            'rows' => $inbox->rows($filters),
            'unread' => $inbox->unreadCount($filters),
            'pageNames' => $this->pageNames(),
            'open' => $request->integer('c') ?: null,
        ]);
    }

    public function sync(PancakeInbox $inbox): JsonResponse
    {
        try {
            $result = $inbox->sync();
        } catch (Throwable $e) {
            report($e);

            return response()->json(['ran' => false, 'saved' => 0, 'error' => 'Couldn\'t reach Pancake. The list shows the last chats saved.'], 502);
        }

        return response()->json($result + ['failed' => $inbox->failedPages(), 'synced_at' => $inbox->syncedAt()]);
    }

    /**
     * A chat's latest messages from Pancake; with ?loaded= the ones before those (Older messages).
     */
    public function chat(Request $request, PancakeInboxChat $pancakeInboxChat, PancakeInbox $inbox): View
    {
        $loaded = max(0, min(1000, $request->integer('loaded')));
        $messages = [];
        $error = null;

        try {
            $messages = $inbox->messages($pancakeInboxChat, $loaded);
        } catch (Throwable $e) {
            report($e);
            $error = 'Couldn\'t load this chat from Pancake. Open it in Pancake or try again in a minute.';
        }

        return view($loaded ? 'pancake-inbox._messages' : 'pancake-inbox._chat', [
            'conversation' => $pancakeInboxChat,
            'messages' => $messages,
            'error' => $error,
            'loaded' => $loaded + count($messages),
            'pageName' => $this->pageNames()[$pancakeInboxChat->page_id] ?? null,
            'pancakeUrl' => LeadChat::url(['page_id' => $pancakeInboxChat->page_id, 'conversation_id' => $pancakeInboxChat->conversation_id]),
        ]);
    }

    /**
     * The customer's notes and latest orders with waybills, from Pancake POS (kept a few minutes).
     */
    public function info(PancakeInboxChat $pancakeInboxChat, PancakeCustomerPanel $panel): View
    {
        $info = null;
        $infoError = null;

        try {
            $info = $panel->for((string) $pancakeInboxChat->phone_key);
        } catch (Throwable $e) {
            report($e);
            $infoError = 'Couldn\'t read their orders from Pancake. Try again in a minute.';
        }

        return view('pancake-inbox._info', [
            'conversation' => $pancakeInboxChat,
            'info' => $info,
            'infoError' => $infoError,
            'pageName' => $this->pageNames()[$pancakeInboxChat->page_id] ?? null,
        ]);
    }

    /**
     * @return array{tab: string, page: ?string, q: ?string, unread: bool, customer: bool}
     */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'tab' => ['nullable', 'in:all,ai,ready'],
            'page' => ['nullable', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:100'],
            'unread' => ['nullable', 'boolean'],
            'customer' => ['nullable', 'boolean'],
        ]);

        return [
            'tab' => $data['tab'] ?? 'all',
            'page' => $data['page'] ?? null,
            'q' => $data['q'] ?? null,
            'unread' => (bool) ($data['unread'] ?? false),
            'customer' => (bool) ($data['customer'] ?? false),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function pageNames(): array
    {
        return PancakePage::pluck('name', 'page_id')->all();
    }
}
