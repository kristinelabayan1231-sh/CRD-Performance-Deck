<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\SmsPromo;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\LeadGenerator;
use App\Services\SmsPromos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SMS Reminders → Templates: each CRA's own restock texts per product and customer type (reminders, the first text with
 * promos for first-time buyers and lapsed customers, follow-ups; {promos} lists the promos she ticks), and the name she
 * goes by in them ({cra_name}). A CRA sees and edits only hers; someone who can see every CRA's texts picks the CRA.
 */
class SmsTemplateController extends Controller
{
    public function index(Request $request): View
    {
        $owner = self::owner($request);
        $templates = SmsTemplate::with('product')->where('user_id', $owner?->id)->orderByDesc('is_active')->orderBy('name')->get();
        $products = Product::where('is_tsd', false)->orderBy('name')->get(['id', 'name']);
        $preset = $request->validate([
            'purpose' => ['nullable', Rule::in(array_keys(SmsTemplate::PURPOSES))],
            'product' => ['nullable', 'integer'],
        ]);

        return view('sms-reminders.templates', [
            'owner' => $owner,
            'isOwn' => $owner?->is($request->user()) ?? false,
            'cras' => $request->user()->can('sms_reminders.view_all') ? LeadGenerator::cras() : collect(),
            'templates' => $templates,
            'selected' => $request->query('new') ? null : ($templates->firstWhere('id', (int) $request->query('template')) ?? $templates->first()),
            'products' => $products,
            'followUps' => self::followUpsByProduct($templates, $products),
            // First text with promos: the one for any product first, then by product
            'firstTimes' => $templates->where('purpose', SmsTemplate::FIRST_TIME)->sortBy(fn (SmsTemplate $template) => [$template->product_id === null ? 0 : 1, $template->product?->name])->values(),
            // Promos by product (SmsPromoController) and the promo message the AI agent sends
            'promos' => SmsPromo::where('user_id', $owner?->id)->orderBy('price')->orderBy('id')->get()->groupBy('product_id'),
            'promoBody' => $owner ? SmsPromos::bodyFor($owner) : (string) config('sms_reminders.promo_body'),
            // "Set text" on a product: a new follow-up for it, filled in
            'preset' => ['purpose' => $preset['purpose'] ?? null, 'product' => $products->firstWhere('id', (int) ($preset['product'] ?? 0))],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $owner = self::owner($request);
        abort_unless($owner, 404);
        $template = SmsTemplate::create([...$this->validated($request, $owner), 'user_id' => $owner->id, 'updated_by' => $request->user()->id]);

        return redirect()->route('sms-reminders.templates.index', self::query($request, $owner, ['template' => $template->id]))->with('status', "Template \"{$template->name}\" added.");
    }

    public function update(Request $request, SmsTemplate $smsTemplate): RedirectResponse
    {
        $this->authorizeOwner($request->user(), $smsTemplate);
        $smsTemplate->update([...$this->validated($request, $smsTemplate->owner), 'updated_by' => $request->user()->id]);

        return redirect()->route('sms-reminders.templates.index', self::query($request, $smsTemplate->owner, ['template' => $smsTemplate->id]))->with('status', "Template \"{$smsTemplate->name}\" saved.");
    }

    public function destroy(Request $request, SmsTemplate $smsTemplate): RedirectResponse
    {
        $this->authorizeOwner($request->user(), $smsTemplate);
        $smsTemplate->delete();

        return redirect()->route('sms-reminders.templates.index', self::query($request, $smsTemplate->owner))->with('status', "Template \"{$smsTemplate->name}\" deleted.");
    }

    /**
     * The name a CRA goes by in her texts ({cra_name}), e.g. her code name; blank goes back to her display name.
     */
    public function name(Request $request): RedirectResponse
    {
        $owner = self::owner($request);
        abort_unless($owner, 404);
        $data = $request->validate(['sms_name' => ['nullable', 'string', 'max:60']], [], ['sms_name' => 'name in texts']);
        $owner->update(['sms_name' => trim((string) ($data['sms_name'] ?? '')) ?: null]);

        return redirect()->route('sms-reminders.templates.index', self::query($request, $owner))->with('status', "Texts now say \"{$owner->smsName()}\".");
    }

    /**
     * Whose templates: your own; someone who can see every CRA's texts picks the CRA (?cra=), else the first CRA when
     * they aren't one themselves.
     */
    public static function owner(Request $request): ?User
    {
        $user = $request->user();

        if (! $user->can('sms_reminders.view_all')) {
            return $user;
        }

        $cras = LeadGenerator::cras();
        $picked = (int) $request->input('cra');

        return $cras->firstWhere('id', $picked) ?? ($cras->contains('id', $user->id) ? $user : $cras->first());
    }

    private function authorizeOwner(User $user, SmsTemplate $template): void
    {
        abort_unless((int) $template->user_id === $user->id || $user->can('sms_reminders.view_all'), 403);
    }

    /**
     * The page's query: the CRA picked, when it isn't you, plus $extra.
     *
     * @param  array<string, int>  $extra
     * @return array<string, int>
     */
    /**
     * Each product with the follow-up text its customers get (Follow-up by product): the CRA's active follow-up for that
     * product, the one for every customer type first; null when the built-in follow-up goes out.
     *
     * @param  Collection<int, SmsTemplate>  $templates
     * @param  Collection<int, Product>  $products
     * @return Collection<int, array{product: Product, template: ?SmsTemplate}>
     */
    private static function followUpsByProduct(Collection $templates, Collection $products): Collection
    {
        $followUps = $templates->filter(fn (SmsTemplate $template) => $template->is_active && $template->isFollowUp() && $template->product_id !== null);

        return $products->map(fn (Product $product) => [
            'product' => $product,
            'template' => $followUps->where('product_id', $product->id)->sortBy(fn (SmsTemplate $template) => $template->customer_type === null ? 0 : 1)->first(),
        ]);
    }

    public static function query(Request $request, ?User $owner, array $extra = []): array
    {
        // Shown inside the Exclusive Lead Tracker's Settings (embed): stay there after saving.
        return ($owner && ! $owner->is($request->user()) ? ['cra' => $owner->id] : []) + $extra + ($request->boolean('embed') ? ['embed' => 1] : []);
    }

    /**
     * @return array{name: string, purpose: string, product_id: ?int, customer_type: ?string, body: string, is_active: bool, promo_ids: ?list<int>}
     */
    private function validated(Request $request, ?User $owner): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'purpose' => ['required', Rule::in(array_keys(SmsTemplate::PURPOSES))],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where(fn ($query) => $query->where('is_tsd', false))],
            'customer_type' => ['nullable', Rule::in(array_keys(config('sms_reminders.customer_types')))],
            'body' => ['required', 'string', 'max:480'],
            'is_active' => ['sometimes', 'boolean'],
            'promo_ids' => ['nullable', 'array'],
            'promo_ids.*' => ['integer'],
        ], [], ['body' => 'message']);

        // Ticked promos: only the CRA's own, for the template's product; none ticked = all in effect.
        $productId = $data['product_id'] ?? null;
        $ticked = $productId && str_contains($data['body'], '{promos}') ? SmsPromo::where('user_id', $owner?->id)->where('product_id', $productId)
            ->whereIn('id', $data['promo_ids'] ?? [])->orderBy('price')->orderBy('id')->pluck('id')->all() : [];

        return [
            'name' => $data['name'],
            'purpose' => $data['purpose'],
            'body' => $data['body'],
            'product_id' => $data['product_id'] ?? null,
            'customer_type' => $data['customer_type'] ?? null,
            'is_active' => $request->boolean('is_active'),
            'promo_ids' => $ticked === [] ? null : $ticked,
        ];
    }
}
