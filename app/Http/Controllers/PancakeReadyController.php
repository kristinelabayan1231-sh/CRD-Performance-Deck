<?php

namespace App\Http\Controllers;

use App\Models\CustomerAccount;
use App\Models\OrderDraft;
use App\Models\PancakeInboxChat;
use App\Models\PancakePage;
use App\Models\PancakeReadyOrder;
use App\Models\Role;
use App\Models\User;
use App\Services\LeadChat;
use App\Services\LeadGenerator;
use App\Services\PancakeClient;
use App\Services\PancakeCustomerPanel;
use App\Services\PancakeInbox;
use App\Services\PancakeOrderCreator;
use App\Support\OrderDraftForm;
use App\Support\WorkingDate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

/**
 * Pancake Chats → Ready to Order: chats a CRA marked ready to order in the Inbox (the AI agent isn't connected yet),
 * oldest first. Check before creating shows the chat's latest messages beside the customer's last waybill, so the CRA
 * compares the name, numbers and address by hand. Create order is the SMS Ready to order form with the seller (CRA)
 * picked; the order goes to Pancake POS as a Facebook order of that chat, with the CRD tag picked and no exclusive-list
 * tag. Not interested and Remove take the customer off.
 */
class PancakeReadyController extends Controller
{
    /** Reasons for Not interested: stored label. */
    public const NOT_INTERESTED_REASONS = [
        'has_stock' => 'May stock pa',
        'changed_mind' => 'Nagbago ang isip',
        'price' => 'Mahal / walang budget',
        'bought_elsewhere' => 'Bumili na sa iba',
        'wrong_number' => 'Wrong number',
        'other' => 'Other',
    ];

    public function index(Request $request, PancakeInbox $inbox, PancakeCustomerPanel $panel, PancakeOrderCreator $creator, PancakeClient $pancake): View
    {
        $list = PancakeReadyOrder::open()->with(['chat', 'marker'])->orderBy('id')->get();
        $ready = $list->firstWhere('id', $request->integer('r')) ?? $list->first();

        $messages = [];
        $chatError = null;
        $info = null;
        $infoError = null;
        $form = null;
        $formError = null;
        if ($ready) {
            try {
                $messages = array_slice($inbox->messages($ready->chat), -15);
            } catch (Throwable $e) {
                report($e);
                $chatError = 'Couldn\'t load the chat from Pancake. Open it in Pancake or try again.';
            }
            try {
                $info = $panel->for($ready->phone_key);
            } catch (Throwable $e) {
                report($e);
                $infoError = 'Couldn\'t read their last order from Pancake. Try again in a minute.';
            }
            try {
                $form = OrderDraft::open()->where('phone_key', $ready->phone_key)->latest('id')->first()?->data
                    ?? [...$creator->prefillFor($ready->phone_key, $ready->chat->customer_name), 'page_id' => $ready->chat->page_id];
            } catch (Throwable $e) {
                report($e);
                $formError = 'Couldn\'t read their last order from Pancake: '.$e->getMessage().' Try again in a minute.';
            }
        }

        return view('pancake-inbox.ready', [
            'list' => $list,
            'ready' => $ready,
            'messages' => $messages,
            'chatError' => $chatError,
            'info' => $info,
            'infoError' => $infoError,
            'form' => $form,
            'formError' => $formError,
            'products' => $form !== null ? rescue(fn () => $pancake->productVariations(), [], false) : [],
            'sellers' => $this->sellers(),
            'sellerId' => $ready ? $this->defaultSeller($ready, $request->user()) : null,
            'pageNames' => PancakePage::pluck('name', 'page_id')->all(),
            'pancakeUrl' => $ready ? LeadChat::url(['page_id' => $ready->chat->page_id, 'conversation_id' => $ready->chat->conversation_id]) : null,
            'reasons' => self::NOT_INTERESTED_REASONS,
        ]);
    }

    /**
     * Inbox → Mark ready to order.
     */
    public function mark(Request $request, PancakeInboxChat $pancakeInboxChat): RedirectResponse
    {
        $ready = $pancakeInboxChat->openReady ?? PancakeReadyOrder::create([
            'pancake_inbox_chat_id' => $pancakeInboxChat->id,
            'phone_key' => $pancakeInboxChat->phone_key,
            'marked_by' => $request->user()->id,
            'status' => PancakeReadyOrder::OPEN,
        ]);

        return redirect()->route('pancake-chats.ready.index', ['r' => $ready->id])
            ->with('status', ($pancakeInboxChat->customer_name ?: 'The customer').' is on Ready to Order.');
    }

    public function draft(Request $request, PancakeReadyOrder $pancakeReadyOrder): RedirectResponse
    {
        $this->saveDraft($request, $pancakeReadyOrder);

        return redirect()->route('pancake-chats.ready.index', ['r' => $pancakeReadyOrder->id])->with('status', 'Order draft saved. Nothing was sent to Pancake.');
    }

    public function create(Request $request, PancakeReadyOrder $pancakeReadyOrder, PancakeOrderCreator $creator, PancakeClient $pancake): RedirectResponse
    {
        abort_unless($pancakeReadyOrder->status === PancakeReadyOrder::OPEN, 409, 'This customer is no longer on Ready to Order.');
        $draft = $this->saveDraft($request, $pancakeReadyOrder);
        $chat = $pancakeReadyOrder->chat;

        try {
            // The order is a Facebook order of this exact chat; Pancake's customer record comes from their last order in it.
            $known = rescue(fn () => $pancake->chatLinkFor($chat->phone_key, $chat->page_id), null, false);
            $link = ['conversation_id' => $chat->conversation_id, 'post_id' => null,
                'customer_id' => ($known['conversation_id'] ?? null) === $chat->conversation_id ? ($known['customer_id'] ?? null) : null];
            ['order_id' => $orderId, 'warnings' => $warnings] = $creator->create($draft, $request->user(), $link, exclusiveTag: false);
        } catch (RuntimeException $e) {
            $draft->update(['error' => mb_substr($e->getMessage(), 0, 250)]);

            return redirect()->route('pancake-chats.ready.index', ['r' => $pancakeReadyOrder->id])->withErrors(['order' => $e->getMessage()]);
        }

        $pancakeReadyOrder->close(PancakeReadyOrder::ORDERED, $request->user(), orderId: $orderId);
        app(PancakeCustomerPanel::class)->forget($chat->phone_key);
        $status = "Order #{$orderId} created in Pancake (New) under {$draft->cra->pancake_name}, linked to the chat.";
        if ($warnings !== []) {
            $status .= ' Check it in Pancake: '.implode('; ', $warnings).'.';
        }

        return redirect()->route('pancake-chats.ready.index')->with('status', $status);
    }

    public function notInterested(Request $request, PancakeReadyOrder $pancakeReadyOrder): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(self::NOT_INTERESTED_REASONS))],
            'note' => ['nullable', 'string', 'max:200', 'required_if:reason,other'],
        ], [], ['note' => 'reason']);
        $label = self::NOT_INTERESTED_REASONS[$data['reason']].(filled($data['note'] ?? null) ? ': '.$data['note'] : '');
        $pancakeReadyOrder->close(PancakeReadyOrder::NOT_INTERESTED, $request->user(), $label);

        return redirect()->route('pancake-chats.ready.index')->with('status', ($pancakeReadyOrder->chat->customer_name ?: 'The customer').' is off Ready to Order: '.$label.'.');
    }

    public function remove(Request $request, PancakeReadyOrder $pancakeReadyOrder): RedirectResponse
    {
        $pancakeReadyOrder->close(PancakeReadyOrder::REMOVED, $request->user(), 'Removed (marked by mistake)');

        return redirect()->route('pancake-chats.ready.index')->with('status', ($pancakeReadyOrder->chat->customer_name ?: 'The customer').' was taken off Ready to Order.');
    }

    /**
     * The form as the customer's open draft, under the CRA picked. The order's page is always the chat's page.
     */
    private function saveDraft(Request $request, PancakeReadyOrder $ready): OrderDraft
    {
        $sellers = $this->sellers();
        $data = $request->validate([...OrderDraftForm::rules(), 'cra_id' => ['required', 'integer', Rule::in($sellers->modelKeys())]], [], ['cra_id' => 'seller (CRA)']);
        $form = [...OrderDraftForm::form(collect($data)->except('cra_id')->all()), 'page_id' => $ready->chat->page_id];

        $draft = OrderDraft::open()->where('phone_key', $ready->phone_key)->latest('id')->first() ?? new OrderDraft(['phone_key' => $ready->phone_key]);
        $draft->fill(['user_id' => $data['cra_id'], 'data' => $form])->save();
        $ready->update(['cra_id' => $data['cra_id']]);

        return $draft->load('cra');
    }

    /**
     * Who an order can go in under: today's CRAs (and supervisors who sell as one) with a Pancake account name.
     *
     * @return Collection<int, User>
     */
    private function sellers(): Collection
    {
        return LeadGenerator::salesCrasOn(WorkingDate::realToday())->filter(fn (User $user) => filled($user->pancake_name))->values();
    }

    /**
     * The seller picked before, else the customer's own CRA (High AOV / VIP), else the signed-in CRA.
     */
    private function defaultSeller(PancakeReadyOrder $ready, User $user): ?int
    {
        return $ready->cra_id
            ?? CustomerAccount::where('phone_key', $ready->phone_key)->value('assigned_cra_id')
            ?? ($user->role?->slug === Role::CRA ? $user->id : null);
    }
}
