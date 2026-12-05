<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\SmsDeclineReason;
use App\Services\LeadGenerator;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Conversations → Reasons: why customers said they won't order, as the AI follow-up agent saved each "no" (a category
 * and their own words), for a month: counts per reason, the top reason per product and the latest answers. A CRA sees
 * her own customers; someone who sees every CRA's texts picks the CRA or sees all.
 */
class SmsReasonController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'product' => ['nullable', 'integer'],
            'cra' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        $craId = $user->can('sms_reminders.view_all') ? ($filters['cra'] ?? null) : $user->id;
        $month = CarbonImmutable::createFromFormat('Y-m-d', ($filters['month'] ?? SmsSettings::now()->format('Y-m')).'-01', config('segmentation.timezone'))->startOfDay();

        $scope = fn (): Builder => SmsDeclineReason::query()
            ->whereBetween('created_at', [$month->utc(), $month->endOfMonth()->utc()])
            ->when($craId, fn (Builder $q) => $q->where('user_id', $craId))
            ->when($filters['product'] ?? null, fn (Builder $q, $product) => $q->where('product_id', $product));

        $byCategory = $scope()->selectRaw('category, count(*) as n')->groupBy('category')->orderByDesc('n')->pluck('n', 'category');
        $byProduct = $scope()->whereNotNull('product_id')->selectRaw('product_id, category, count(*) as n')->groupBy('product_id', 'category')->get()
            ->groupBy('product_id')
            ->map(fn ($rows) => ['total' => (int) $rows->sum('n'), 'top' => $rows->sortByDesc('n')->first()])
            ->sortByDesc('total');
        $latest = $scope()->with(['product:id,name', 'cra:id,name,display_name', 'reply:id,follow_up_on'])->latest('id')->paginate(50)->withQueryString();
        $names = RestockReminder::whereIn('phone_key', $latest->getCollection()->pluck('phone_key'))->orderByDesc('remind_on')
            ->get(['phone_key', 'customer_name'])->unique('phone_key')->pluck('customer_name', 'phone_key');

        return view('sms-reminders.reasons', [
            'month' => $month,
            'craId' => $craId,
            'productId' => $filters['product'] ?? null,
            'byCategory' => $byCategory,
            'total' => (int) $byCategory->sum(),
            'customers' => $scope()->distinct()->count('phone_key'),
            'byProduct' => $byProduct,
            'productNames' => Product::whereIn('id', $byProduct->keys())->pluck('name', 'id'),
            'latest' => $latest,
            'names' => $names,
            'products' => Product::crd()->orderBy('name')->get(['id', 'name']),
            'cras' => $user->can('sms_reminders.view_all') ? LeadGenerator::cras() : collect(),
        ]);
    }
}
