<?php

namespace App\Http\Controllers;

use App\Models\SmsPromo;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * SMS Templates → Promos by product and Promo message: each CRA's own promos per product, which are in effect, and the
 * message the AI follow-up agent sends with them (SmsPromos). A CRA changes only hers; someone who can see every CRA's
 * texts works on the CRA picked, as on the rest of the Templates page.
 */
class SmsPromoController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $owner = SmsTemplateController::owner($request);
        abort_unless($owner, 404);
        $promo = SmsPromo::create([...$this->validated($request), 'user_id' => $owner->id, 'updated_by' => $request->user()->id]);

        return $this->back($request, $owner, "Promo \"{$promo->name}\" added.");
    }

    public function update(Request $request, SmsPromo $smsPromo): RedirectResponse
    {
        $this->authorizeOwner($request->user(), $smsPromo);
        $smsPromo->update([...$this->validated($request), 'updated_by' => $request->user()->id]);

        return $this->back($request, $smsPromo->owner, "Promo \"{$smsPromo->name}\" saved.");
    }

    /**
     * In effect on/off: only promos in effect are offered by the AI.
     */
    public function toggle(Request $request, SmsPromo $smsPromo): RedirectResponse
    {
        $this->authorizeOwner($request->user(), $smsPromo);
        $smsPromo->update(['is_active' => ! $smsPromo->is_active, 'updated_by' => $request->user()->id]);

        return $this->back($request, $smsPromo->owner, "\"{$smsPromo->name}\" is ".($smsPromo->is_active ? 'in effect.' : 'off.'));
    }

    public function destroy(Request $request, SmsPromo $smsPromo): RedirectResponse
    {
        $this->authorizeOwner($request->user(), $smsPromo);
        $smsPromo->delete();

        return $this->back($request, $smsPromo->owner, "Promo \"{$smsPromo->name}\" deleted.");
    }

    /**
     * The CRA's promo message; the default text (or a blank one) goes back to the built-in message.
     */
    public function message(Request $request): RedirectResponse
    {
        $owner = SmsTemplateController::owner($request);
        abort_unless($owner, 404);
        $data = $request->validate([
            'promo_body' => ['required', 'string', 'max:480', function (string $attribute, mixed $value, Closure $fail) {
                if (! str_contains((string) $value, '{promos}')) {
                    $fail('The promo message needs {promos}, where the promos in effect go.');
                }
            }],
        ], [], ['promo_body' => 'promo message']);

        $body = trim($data['promo_body']);
        $owner->forceFill(['sms_promo_body' => $body === trim((string) config('sms_reminders.promo_body')) ? null : $body])->save();

        return $this->back($request, $owner, 'Promo message saved.');
    }

    private function authorizeOwner(User $user, SmsPromo $promo): void
    {
        abort_unless((int) $promo->user_id === $user->id || $user->can('sms_reminders.view_all'), 403);
    }

    private function back(Request $request, ?User $owner, string $status): RedirectResponse
    {
        return redirect()->to(route('sms-reminders.templates.index', SmsTemplateController::query($request, $owner)).'#promos')->with('status', $status);
    }

    /**
     * @return array{product_id: int, name: string, price: int, quantity: int, is_active: bool}
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where(fn ($query) => $query->where('is_tsd', false))],
            'name' => ['required', 'string', 'max:100'],
            'price' => ['required', 'integer', 'min:1', 'max:1000000'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ], [], ['name' => 'promo', 'quantity' => 'bottles in the order']);

        return [
            'product_id' => (int) $data['product_id'],
            'name' => trim($data['name']),
            'price' => (int) $data['price'],
            'quantity' => (int) $data['quantity'],
            'is_active' => $request->boolean('is_active'),
        ];
    }
}
