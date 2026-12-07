<?php

namespace App\Http\Controllers;

use App\Models\OrderDraft;
use App\Models\RestockReminder;
use App\Models\SmsAiFlow;
use App\Models\User;
use App\Services\PancakeClient;
use App\Services\PancakeCustomerPanel;
use App\Services\PancakeOrderCreator;
use App\Services\SmsConversations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

/**
 * Exclusive Lead Tracker → Ready to order: customers who replied YES and haven't ordered since, newest first, with their
 * chat, Call and Mark reordered, and a customer panel like Pancake's. Information shows their notes (a CRA adds one to
 * the customer in Pancake) and latest orders with waybills (PancakeCustomerPanel). Create order is the order filled in
 * from their last Pancake order (PancakeOrderCreator); Save draft keeps it here, Create makes it in Pancake POS. A CRA
 * sees her own customers; who sees every CRA's texts picks the CRA.
 */
class ReadyToOrderController extends Controller
{
    public function index(Request $request, SmsConversations $conversations, PancakeOrderCreator $creator, PancakeClient $pancake, PancakeCustomerPanel $panel): View
    {
        $user = $request->user();
        $filters = $request->validate([
            'cra' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'order' => ['nullable', 'boolean'],
            'all' => ['nullable', 'boolean'],
        ]);
        $craId = $user->can('sms_reminders.view_all') ? ($filters['cra'] ?? null) : $user->id;
        $threads = $conversations->threads($craId, 'ready', $filters['q'] ?? null, max(1, $request->integer('page', 1)));
        $drafts = OrderDraft::open()->whereIn('phone_key', $threads->pluck('phone_key'))->pluck('phone_key')->flip();
        // The AI follow-up agent's part: confirmed by the customer by text, or handed over (why), the latest per customer.
        $aiFlows = SmsAiFlow::whereIn('phone_key', $threads->pluck('phone_key'))->whereIn('stage', [SmsAiFlow::CONFIRMED, SmsAiFlow::HANDED_OVER])
            ->orderBy('id')->get()->keyBy('phone_key');
        // Opens on the first customer to call: confirmed by text first, then handed over by the AI, then the rest.
        $first = $threads->sortBy(fn (array $row) => match (($aiFlows[$row['phone_key']] ?? null)?->stage) {
            SmsAiFlow::CONFIRMED => 0, SmsAiFlow::HANDED_OVER => 1, default => 2
        })->first();
        $page = $conversations->page($user, $craId, $filters['phone'] ?? $first['phone_key'] ?? null, (bool) ($filters['all'] ?? false));

        // Create order: the saved draft, else filled in from their last Pancake order.
        $form = null;
        $formError = null;
        if (($filters['order'] ?? false) && $page['thread']) {
            $draft = OrderDraft::open()->where('phone_key', $page['phone'])->latest('id')->first();
            try {
                $form = $draft?->data ?? $creator->prefill($page['phone'], $page['thread']['latest']);
            } catch (Throwable $e) {
                report($e);
                $formError = 'Couldn\'t read their last order from Pancake: '.$e->getMessage().' Try again in a minute.';
            }
        }

        // Information: their notes and latest orders from Pancake.
        $info = null;
        $infoError = null;
        if (! ($filters['order'] ?? false) && $page['thread']) {
            try {
                $info = $panel->for($page['phone']);
            } catch (Throwable $e) {
                report($e);
                $infoError = 'Couldn\'t read their orders from Pancake: '.$e->getMessage().' Try again in a minute.';
            }
        }

        return view('sms-reminders.ready', [
            ...$page,
            'tab' => ($filters['order'] ?? false) ? 'order' : 'info',
            'info' => $info,
            'infoError' => $infoError,
            'threads' => $threads,
            'drafts' => $drafts,
            'aiFlows' => $aiFlows,
            'form' => $form,
            'formError' => $formError,
            'products' => $form !== null ? rescue(fn () => $pancake->productVariations(), [], false) : [],
        ]);
    }

    /**
     * Information → add a note: saved on the customer in Pancake, signed with the CRA's name.
     */
    public function note(Request $request, string $phoneKey, PancakeCustomerPanel $panel): RedirectResponse
    {
        $latest = RestockReminder::where('phone_key', $phoneKey)->orderByDesc('remind_on')->orderByDesc('id')->firstOrFail();
        abort_unless($latest->user_id === $request->user()->id || $request->user()->can('sms_reminders.view_all'), 403);
        $data = $request->validate(['message' => ['required', 'string', 'max:500']]);
        $back = redirect()->route('sms-reminders.ready.index', array_filter(['cra' => $request->input('cra'), 'phone' => $phoneKey]));

        try {
            $panel->addNote($phoneKey, $data['message'], $request->user());
        } catch (RuntimeException $e) {
            return $back->withInput()->withErrors(['note' => $e->getMessage()]);
        }

        return $back->with('status', 'Note saved to the customer in Pancake.');
    }

    public function draft(Request $request, string $phoneKey): RedirectResponse
    {
        $this->saveDraft($request, $phoneKey);

        return redirect()->route('sms-reminders.ready.index', $this->query($request, $phoneKey))->with('status', 'Order draft saved. Nothing was sent to Pancake.');
    }

    public function create(Request $request, string $phoneKey, PancakeOrderCreator $creator): RedirectResponse
    {
        $draft = $this->saveDraft($request, $phoneKey);

        try {
            ['order_id' => $orderId, 'warnings' => $warnings] = $creator->create($draft, $request->user());
        } catch (RuntimeException $e) {
            $draft->update(['error' => mb_substr($e->getMessage(), 0, 250)]);

            return redirect()->route('sms-reminders.ready.index', $this->query($request, $phoneKey))->withErrors(['order' => $e->getMessage()]);
        }

        app(PancakeCustomerPanel::class)->forget($phoneKey);
        $status = "Order #{$orderId} created in Pancake (New). ".($draft->data['bill_full_name'] ?: 'The customer').' is marked reordered.';
        if ($warnings !== []) {
            $status .= ' Check it in Pancake: '.implode('; ', $warnings).'.';
        }

        return redirect()->route('sms-reminders.ready.index', array_filter(['cra' => $request->input('cra')]))->with('status', $status);
    }

    /**
     * The form as an open draft of the customer's CRA. An item with quantity 0 is taken off; the empty row adds a product.
     */
    private function saveDraft(Request $request, string $phoneKey): OrderDraft
    {
        $latest = RestockReminder::with('cra')->where('phone_key', $phoneKey)->orderByDesc('remind_on')->orderByDesc('id')->firstOrFail();
        abort_unless($latest->user_id === $request->user()->id || $request->user()->can('sms_reminders.view_all'), 403);
        abort_unless($latest->cra instanceof User, 422, 'This customer has no CRA.');

        $data = $request->validate([
            'bill_full_name' => ['required', 'string', 'max:120'],
            'bill_phone_number' => ['required', 'string', 'max:20'],
            'address' => ['required', 'string', 'max:300'],
            'original_address' => ['nullable', 'string', 'max:300'],
            'province_id' => ['nullable', 'string', 'max:40'],
            'district_id' => ['nullable', 'string', 'max:40'],
            'commune_id' => ['nullable', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:200'],
            'items' => ['array'],
            'items.*.variation_id' => ['nullable', 'string', 'max:64'],
            'items.*.product_id' => ['nullable', 'string', 'max:64'],
            'items.*.name' => ['nullable', 'string', 'max:200'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:999'],
            'items.*.price' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'page_id' => ['nullable', 'string', 'max:40'],
            'warehouse_id' => ['nullable', 'string', 'max:64'],
            'shipping_fee' => ['required', 'integer', 'min:0', 'max:100000'],
            'free_shipping' => ['nullable', 'boolean'],
            'discount' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:500'],
            'note_print' => ['nullable', 'string', 'max:300'],
            'last_order' => ['nullable', 'string', 'max:40'],
        ]);

        // A product added from the list brings only its variation: its name, product and price come from Pancake.
        $catalog = null;
        $data['items'] = collect($data['items'] ?? [])->map(function (array $item) use (&$catalog) {
            if (filled($item['variation_id'] ?? null) && blank($item['name'] ?? null)) {
                $catalog ??= collect(rescue(fn () => app(PancakeClient::class)->productVariations(), [], false))->keyBy('variation_id');
                $known = $catalog[$item['variation_id']] ?? null;
                $item = [...$item, 'name' => $known['name'] ?? 'Product', 'product_id' => $known['product_id'] ?? null, 'price' => $item['price'] ?? $known['price'] ?? 0];
            }

            return $item;
        })->all();

        // Free shipping: no shipping fee on the order.
        $data['free_shipping'] = (bool) ($data['free_shipping'] ?? false);
        if ($data['free_shipping']) {
            $data['shipping_fee'] = 0;
        }
        $data['discount'] = (int) ($data['discount'] ?? 0);

        $addressKept = trim($data['address']) === trim((string) ($data['original_address'] ?? ''));
        $form = [
            ...collect($data)->except(['items', 'original_address'])->all(),
            // An edited address loses the last order's location ids: Pancake reads the new one.
            'province_id' => $addressKept ? ($data['province_id'] ?? null) : null,
            'district_id' => $addressKept ? ($data['district_id'] ?? null) : null,
            'commune_id' => $addressKept ? ($data['commune_id'] ?? null) : null,
            'location' => $addressKept ? ($data['location'] ?? null) : null,
            'items' => collect($data['items'] ?? [])
                ->filter(fn (array $item) => filled($item['variation_id'] ?? null) && (int) ($item['quantity'] ?? 0) > 0)
                ->map(fn (array $item) => ['product_id' => $item['product_id'] ?? null, 'variation_id' => $item['variation_id'], 'name' => (string) ($item['name'] ?? 'Product'),
                    'quantity' => (int) $item['quantity'], 'price' => (int) ($item['price'] ?? 0)])
                ->values()->all(),
        ];

        $draft = OrderDraft::open()->where('phone_key', $phoneKey)->latest('id')->first()
            ?? new OrderDraft(['phone_key' => $phoneKey]);
        $draft->fill(['user_id' => $latest->user_id, 'data' => $form])->save();

        return $draft->load('cra');
    }

    /**
     * @return array<string, mixed>
     */
    private function query(Request $request, string $phoneKey): array
    {
        return array_filter(['cra' => $request->input('cra'), 'phone' => $phoneKey, 'order' => 1]);
    }
}
