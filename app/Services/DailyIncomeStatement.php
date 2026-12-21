<?php

namespace App\Services;

use App\Models\MniDepartment;
use App\Models\MonthlyCostRow;
use App\Models\PancakeOrder;
use App\Models\PcReportEntry;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShecomProductCost;
use App\Models\User;
use App\Support\ProductGroups;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Daily I.S.: each CRA's income statement per product (Settings → Pancake Pages → Product groups there that day) for a
 * day, laid out like the CRAs' sheet. A product card:
 *
 * Leads/inquiries and engagements = the CRA's PC Report Total Inquiries and Total Engagement on the product's pages.
 * Orders = the CRA's Pancake orders on those pages that day, deleted left out and canceled included, as Shecom lists them; an
 * order the CVR Tracker counts for another CRA goes to that CRA, as in the Conversion Breakdown.
 * Gross Sales = the sales of every one of those orders but deleted ones (Shecom's amount once synced), canceled included.
 * Conversion rate = orders ÷ engagements; AOV = Gross Sales ÷ orders.
 * Actual Cancelled = those orders now Canceled, by their status today (Waiting for goods is only restocking, so it counts
 * as any other order; Actual Income's Cancelled still has it, orderFigures()): one that comes back
 * leaves an earlier day's Actual Cancelled. Projected Returns = Gross Sales × the month's % Projected Returns (typed once
 * a month, for every card). Projected Delivered = Gross Sales − Actual Cancelled − Projected Returns. Product Cost = from
 * SHECOM_COSTS_FROM, Shecom's product cost of each order (as Shecom's sales report per CRA and product) once synced; else each
 * item's cost per piece × its pieces (qty × pieces: a 5-bottle bundle bought once is 5). From SHECOM_COSTS_FROM the cost
 * is Shecom's current one (a change shows on earlier days too), by the item's Pancake name ("1 Bottle Sinuxyl"), ₱0 without one; before it, the
 * product's unit cost in Settings → Product Consumption, as the CRD Sales Report sheet had it. Items not on Product
 * Consumption are left out. Days in PRODUCT_COST_OVERRIDES_KEY (Nov 1–2, 2026) take the sheet's Product Cost instead. Pieces are
 * counted as Order Database → Product Report counts them; a TSD upsell add-on on an order with a CRD product isn't the
 * card's product, so its cost is left out (an order of only TSD upsell products keeps theirs). Gross Profit = Projected Delivered − Tax Allocation − Product Cost.
 * Advertising Cost, Ads VAT and VAT on COD Fee = 0. Shipping Fee = orders not canceled × ₱75; COD Fee = Projected Delivered × 2.24%;
 * Fulfillment Fee = orders not canceled × ₱25.
 * Tax Allocation and Salaries to HMO Expense = the CRA's 1M Monthly MNI figure for the month ÷ 24 working days, then ÷ the
 * day's number of products. NET INCOME = Gross Profit − Total Selling Costs − Total Operating Costs.
 *
 * A CRA's card adds up their product cards (so its Tax Allocation and operating costs are their MNI ÷ 24); the department
 * adds up every CRA. A supervisor who sells as a CRA (User Access) gets a card with their sales and Product Cost only:
 * every other cost is 0 (selling costs, Tax Allocation, operating costs), so NET INCOME = Projected Delivered − Product Cost. The MNI shares its
 * costs among the CRAs only, so the CRAs' shares don't change.
 */
class DailyIncomeStatement
{
    /** The MNI's monthly figures are spread over this many working days. */
    public const WORKING_DAYS = 24;

    public const SHIPPING_PER_ORDER = 75;

    public const FULFILLMENT_PER_ORDER = 25;

    public const COD_RATE = 0.0224;

    /** The first day Product Cost comes from Shecom; earlier days keep the Settings unit costs (the sheet's). */
    public const SHECOM_COSTS_FROM = '2026-11-03';

    /**
     * Product Cost taken from the CRD Sales Report sheet for some days (Nov 1–2, 2026):
     * {"Y-m-d": {"CRA display name": {"PRODUCT_ORDER key": amount}}}; a CRA or product not listed is ₱0 that day.
     */
    public const PRODUCT_COST_OVERRIDES_KEY = 'daily_is.product_cost_overrides';

    /** % Projected Returns per month (Y-m => percent as typed). */
    public const RETURNS_KEY = 'daily_is.returns_pct';

    /** Operating costs, in statement order: key => label. */
    public const OPERATING = [
        'salaries' => 'Salaries', 'communication' => 'Communication Allowance', 'thirteenth_month' => '13th Month Allowance',
        'sil' => 'SIL', 'gov_benefits' => 'Government Benefits', 'misc' => 'Miscellaneous expenses',
        ...MniDepartment::OPERATING,
    ];

    /** Statement lines below the KPIs, as in the sheet: [label, kind, key]; kind 'line', 'total', 'section' or 'net'. */
    public const LINES = [
        ['Gross Sales', 'line', 'gross'],
        ['Actual Cancelled', 'line', 'cancelled'], ['Projected Returns', 'line', 'returns'], ['Projected Delivered', 'line', 'delivered'],
        ['Tax Allocation', 'line', 'tax'], ['Product Cost', 'line', 'product_cost'], ['Gross Profit', 'total', 'gross_profit'],
        ['Selling And Marketing', 'section', null],
        ['Advertising Cost', 'line', 'advertising'], ['Ads VAT', 'line', 'ads_vat'], ['Shipping Fee', 'line', 'shipping'],
        ['COD Fee', 'line', 'cod'], ['VAT on COD Fee', 'line', 'vat_on_cod'], ['Fulfillment Fee', 'line', 'fulfillment'],
        ['Total Selling Costs', 'total', 'selling'],
        ['Operating Costs', 'section', null],
        ['Salaries', 'line', 'salaries'], ['Communication Allowance', 'line', 'communication'], ['13th Month Allowance', 'line', 'thirteenth_month'],
        ['SIL', 'line', 'sil'], ['Government Benefits', 'line', 'gov_benefits'], ['Miscellaneous expenses', 'line', 'misc'],
        ['Product Research', 'line', 'product_research'], ['Magic Fund', 'line', 'magic_fund'], ['Company Assets', 'line', 'company_assets'],
        ['Executive Benefits', 'line', 'executive_benefits'], ['Office Miscellaneous', 'line', 'office_miscellaneous'],
        ['Maintenance Expenses', 'line', 'maintenance_expenses'], ['Consultants', 'line', 'consultants'],
        ["Manager's Allowance", 'line', 'managers_allowance'], ['Birthday Cake Allowance', 'line', 'birthday_cake_allowance'],
        ['Water Bill', 'line', 'water_bill'], ['Internet', 'line', 'internet'], ['Rent', 'line', 'rent'], ['Electricity', 'line', 'electricity'],
        ['Geniusmakers Management Fee', 'line', 'management_fee'], ['Business Development Fund', 'line', 'business_development_fund'],
        ['HMO Expense', 'line', 'hmo_expense'], ['Total Operating Costs', 'total', 'operating'],
        ['NET INCOME', 'net', 'net_income'],
    ];

    /** Settings → Daily I.S.: the product groups deactivated (shown only on a day they have sales). */
    public const DEACTIVATED_KEY = 'daily_is.deactivated_products';

    /**
     * The product cards in order, each with the full name shown on its card: start of the group's name (lower case, no
     * spaces or symbols) => card name.
     *
     * @var array<string, string>
     */
    private const PRODUCT_ORDER = [
        'clearsight' => 'CLEAR SIGHT EYEDROPS',
        'pterygium' => 'PTERYGIUM EYE DROPS',
        'sinuxyl' => 'SINUXYL NASAL SPRAY',
        'canpro' => 'CANPRO HERBAL DRINK',
        'audi' => 'AUDICURE',
        'ginseng' => 'GINSENG',
        'scarcream' => 'SCAR CREAM',
        'nutrilay' => 'NUTRILAY',
        'gallvex' => 'GALLVEX HERBAL DROPS',
        'primeman' => 'PRIME MAN HERBAL TEA',
        'cystora' => 'CYSTORA',
        'rosesoap' => 'ROSE SOAP',
        'medallion' => 'MEDALLION',
    ];

    /** Figures counted from the day's PC Report entries and orders (the rest are worked out from them). */
    private const COUNTED = ['leads', 'engagements', 'orders', 'orders_not_canceled', 'gross', 'cancelled', 'product_cost'];

    /** @var array<string, array<int, array<string, float|int>>> month (Y-m), CRAs and CRD - MC rows => the 1M Monthly MNI per CRA */
    private array $mniByMonth = [];

    /** @var array<string, Collection<int, MonthlyCostRow>> each month's CRD - MC rows, deleted ones too, read once */
    private array $costRows = [];

    public function __construct(private PageOrders $pageOrders, private MonthlyMni $mni, private ProductCatalog $catalog) {}

    /**
     * @param  Collection<int, User>  $cras
     * @return array{products: list<array{slug: string, name: string}>, returnsPct: ?float, cras: array<int, array{total: array<string, int|float|null>, products: array<string, array<string, int|float|null>>}>, department: array{total: array<string, int|float|null>, products: array<string, array<string, int|float|null>>}, missingPage: bool}
     */
    public function day(Collection $cras, CarbonImmutable $day): array
    {
        // A CRA disabled on or before $day doesn't count that day; earlier days keep them.
        $cras = $cras->filter(fn (User $cra) => $cra->wasActiveOn($day))->values();
        // A deactivated product (Settings → Daily I.S.) shows only on a day it has sales.
        $groups = self::inProductOrder(ProductGroups::on($day));
        $deactivated = $this->deactivatedSales($groups, $day);
        $groups = array_values(array_filter($groups, fn (array $group) => $deactivated[$group['slug']] ?? true));
        $groupOf = collect($groups)->flatMap(fn (array $group) => array_fill_keys($group['pages'], $group['slug']));
        $empty = fn () => array_fill_keys(self::COUNTED, 0);

        $figures = [];
        foreach ($cras as $cra) {
            $figures[$cra->id] = [];
            foreach ($groups as $group) {
                $figures[$cra->id][$group['slug']] = $empty();
            }
        }

        $this->entries($cras, $groupOf->keys()->all(), $day, $day)
            ->each(function (PcReportEntry $entry) use (&$figures, $groupOf) {
                $slug = $groupOf[$entry->page];
                $figures[$entry->user_id][$slug]['leads'] += (int) $entry->inquiries;
                $figures[$entry->user_id][$slug]['engagements'] += (int) $entry->engagements;
            });

        ['orders' => $orders, 'missingPage' => $missingPage] = $this->pageOrders->forDay($cras, $groupOf->keys()->all(), $day);
        $groupNames = collect($groups)->pluck('name', 'slug');
        $costs = $orders->isEmpty() ? [] : $this->productCosts($orders->mapWithKeys(fn (array $order) => [$order['id'] => $groupNames[$groupOf[$order['page']]]])->all(), $day);
        foreach ($orders as $order) {
            $product = &$figures[$order['cra']][$groupOf[$order['page']]];
            $product['orders']++;
            $product['orders_not_canceled'] += $order['counted'] ? 1 : 0;
            $product['gross'] += $order['sales'];
            $product['cancelled'] += $order['status'] === PancakeOrder::CANCELED ? $order['sales'] : 0;
            $product['product_cost'] += $costs[$order['id']] ?? 0;
            unset($product);
        }

        // A day whose Product Cost was set from the CRD Sales Report sheet: each CRA's card takes the sheet's figure.
        $sheet = self::productCostOverrides()[$day->toDateString()] ?? null;
        if ($sheet !== null) {
            foreach ($figures as $craId => $products) {
                $name = (string) $cras->firstWhere('id', $craId)?->display_name;
                foreach (array_keys($products) as $slug) {
                    $figures[$craId][$slug]['product_cost'] = (float) ($sheet[$name][self::productKey($groupNames[$slug]) ?? $slug] ?? 0);
                }
            }
        }

        $returnsPct = self::returnsPct($day);
        $shares = $this->shares($cras, $day, max(count($groups), 1));
        // A supervisor selling as a CRA: sales and Product Cost only, every other cost on their card is 0.
        $salesOnly = $cras->filter(fn (User $cra) => $cra->sellsAsCra())->pluck('id')->flip();
        $statements = collect($figures)->map(function (array $products, int $craId) use ($returnsPct, $shares, $salesOnly) {
            $products = array_map(fn (array $counted) => self::statement($counted, $shares[$craId], $returnsPct, $salesOnly->has($craId)), $products);

            return ['total' => self::sum($products), 'products' => $products];
        });
        $departmentProducts = collect($groups)->mapWithKeys(fn (array $group) => [
            $group['slug'] => self::sum($statements->pluck('products')->pluck($group['slug'])->all()),
        ])->all();

        return [
            'products' => array_map(fn (array $group) => [
                'slug' => $group['slug'], 'name' => self::cardName($group['name']), 'deactivated' => isset($deactivated[$group['slug']]),
            ], $groups),
            'returnsPct' => $returnsPct,
            'cras' => $statements->all(),
            'department' => ['total' => self::sum($departmentProducts), 'products' => $departmentProducts],
            'missingPage' => $missingPage,
        ];
    }

    /**
     * The product groups in PRODUCT_ORDER (a group goes where the start of its name, ignoring case, spaces and symbols,
     * matches: "Audi" is AudiCure); groups not in it come after, in the order saved in Settings.
     *
     * @param  list<array{slug: string, name: string, pages: list<string>, added_on: ?string}>  $groups
     * @return list<array{slug: string, name: string, pages: list<string>, added_on: ?string}>
     */
    public static function inProductOrder(array $groups): array
    {
        $keys = array_keys(self::PRODUCT_ORDER);
        $position = fn (string $name) => ($key = self::productKey($name)) === null ? count($keys) : array_search($key, $keys, true);

        return collect($groups)->values()
            ->sortBy(fn (array $group, int $saved) => [$position($group['name']), $saved])
            ->values()->all();
    }

    /**
     * The product groups deactivated in Settings → Daily I.S., by name in lower case.
     *
     * @return list<string>
     */
    public static function deactivated(): array
    {
        return array_values(json_decode((string) Setting::value(self::DEACTIVATED_KEY), true) ?? []);
    }

    /**
     * @param  list<string>  $groups  product group names
     */
    public static function saveDeactivated(array $groups, User $by): void
    {
        Setting::put(self::DEACTIVATED_KEY, json_encode(array_values(array_unique(array_map(fn (string $name) => Str::lower($name), $groups)))), $by);
    }

    /**
     * Each order's Product Cost. From SHECOM_COSTS_FROM, Shecom's own cost of the order once synced (shecom_product_cost,
     * what Shecom's sales report adds up per CRA and product). Otherwise its items on Product Consumption (on $day), each
     * its pieces (qty × pieces) × its Shecom cost per piece now, 0 without one (before SHECOM_COSTS_FROM: the product's
     * Settings unit cost). Only the
     * card's own product counts: another product on the order (a TSD upsell add-on, or e.g. a CanPro on a Prime Man
     * order) is left out, even a TSD product named after the card's (a Sinuxyl Inhaler on a Sinuxyl order). An order with
     * none of the card's product keeps its CRD products (or, with only TSD upsell products, those).
     *
     * @param  array<int, string>  $orderGroups  order id => the name of the product group (card) it's on
     * @return array<int, float> order id => cost
     */
    private function productCosts(array $orderGroups, CarbonImmutable $day): array
    {
        $orderIds = array_keys($orderGroups);
        $fromShecom = $day->toDateString() >= self::SHECOM_COSTS_FROM;
        $shecom = $fromShecom ? ShecomProductCost::current() : [];
        $costs = [];

        foreach (PancakeOrder::whereIn('id', $orderIds)->get(['id', 'items', 'shecom_product_cost']) as $order) {
            $id = $order->id;
            $items = $order->items;
            // Shecom's product cost for the order, as its sales report has it per CRA and product.
            if ($fromShecom && $order->shecom_product_cost !== null) {
                $costs[$id] = (float) $order->shecom_product_cost;

                continue;
            }

            $costs[$id] = 0.0;
            $listed = collect($items ?? [])
                ->map(fn (array $item) => [$item, $this->catalog->matchSold(trim((string) ($item['name'] ?? '')), $day->toDateString())])
                ->filter(fn (array $line) => $line[1] !== null);
            $cardKey = self::productKey($orderGroups[$id]);
            $isCards = fn (Product $product) => ! $product->is_tsd && $cardKey !== null && str_contains((string) preg_replace('/[^a-z0-9]/', '', strtolower($product->name)), $cardKey);
            $counted = match (true) {
                $listed->contains(fn (array $line) => $isCards($line[1])) => $listed->filter(fn (array $line) => $isCards($line[1])),
                $listed->contains(fn (array $line) => ! $line[1]->is_tsd) => $listed->filter(fn (array $line) => ! $line[1]->is_tsd),
                default => $listed,
            };

            foreach ($counted as [$item, $product]) {
                $pieces = max(1, (int) ($item['qty'] ?? 1)) * max(1, (int) ($item['pieces'] ?? 1));
                $costs[$id] += $pieces * ($fromShecom ? ($shecom[mb_strtolower(trim((string) $item['name']))] ?? 0) : (float) $product->unit_cost);
            }
        }

        return $costs;
    }

    /**
     * The deactivated groups among $groups => whether they have sales on $day: any CRA's order on their pages (deleted
     * left out), whichever CRAs are on screen.
     *
     * @param  list<array{slug: string, name: string, pages: list<string>, added_on: ?string}>  $groups
     * @return array<string, bool>
     */
    private function deactivatedSales(array $groups, CarbonImmutable $day): array
    {
        $names = self::deactivated();
        $off = array_values(array_filter($groups, fn (array $group) => in_array(Str::lower($group['name']), $names, true)));
        if ($off === []) {
            return [];
        }

        $groupOf = collect($off)->flatMap(fn (array $group) => array_fill_keys($group['pages'], $group['slug']));
        $sold = $this->pageOrders->forDay(LeadGenerator::salesCrasOn($day), $groupOf->keys()->all(), $day)['orders']
            ->filter(fn (array $order) => $order['sales'] > 0)
            ->map(fn (array $order) => $groupOf[$order['page']])->unique()->all();

        return collect($off)->mapWithKeys(fn (array $group) => [$group['slug'] => in_array($group['slug'], $sold, true)])->all();
    }

    /**
     * The full name on a group's card (PRODUCT_ORDER), or the group's own name when it isn't listed there.
     */
    public static function cardName(string $group): string
    {
        $key = self::productKey($group);

        return $key === null ? $group : self::PRODUCT_ORDER[$key];
    }

    /**
     * The PRODUCT_ORDER key a group or card name starts with, ignoring case, spaces and symbols ("AudiCure" => audi).
     */
    public static function productKey(string $group): ?string
    {
        $squashed = preg_replace('/[^a-z0-9]/', '', strtolower($group));

        return collect(array_keys(self::PRODUCT_ORDER))->first(fn (string $key) => str_starts_with($squashed, $key));
    }

    /**
     * @return array<string, array<string, array<string, float>>>
     */
    public static function productCostOverrides(): array
    {
        return json_decode((string) Setting::value(self::PRODUCT_COST_OVERRIDES_KEY), true) ?? [];
    }

    /**
     * The month's % Projected Returns (5 = 5%), or null when nobody set it (counted as 0).
     */
    public static function returnsPct(CarbonImmutable $day): ?float
    {
        $value = (json_decode((string) Setting::value(self::RETURNS_KEY), true) ?? [])[$day->format('Y-m')] ?? null;

        return $value === null ? null : (float) $value;
    }

    /**
     * Set (or, with null, clear) a month's % Projected Returns.
     */
    public static function saveReturnsPct(CarbonImmutable $month, ?float $percent, User $by): void
    {
        $all = json_decode((string) Setting::value(self::RETURNS_KEY), true) ?? [];
        $all[$month->format('Y-m')] = $percent;

        Setting::put(self::RETURNS_KEY, json_encode(array_filter($all, fn ($value) => $value !== null)), $by);
    }

    /**
     * Each CRA's Tax Allocation and operating costs for one product card: their 1M Monthly MNI figure for the day's month
     * ÷ 24 working days ÷ $products. The MNI is worked out for the CRAs active on $day, as on its own page.
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array<string, float>> cra id => key => amount
     */
    private function shares(Collection $cras, CarbonImmutable $day, int $products): array
    {
        // The month's costs shared among the CRAs active that day (a disabled CRA's share goes to the others from the day
        // they're disabled), with CRD - MC's rows that count that day (a deleted row or a disabled CRA's own row drops out
        // from that day). Worked out once per set of CRAs and rows: the Report Summary adds up every day of a month.
        $dayCras = LeadGenerator::crasOn($day);
        $costRows = MonthlyCostRow::countingOn($day, $this->costRows[$day->format('Y-m')] ??= MonthlyCostRow::ofMonth($day));
        $key = $day->format('Y-m').':'.$dayCras->pluck('id')->implode(',').':'.$costRows->pluck('id')->implode(',');
        $mni = $this->mniByMonth[$key] ??= $this->mni->for($dayCras, $day->startOfMonth(), '1m', $costRows)['cras'];

        return $cras->mapWithKeys(fn (User $cra) => [$cra->id => collect(['tax', ...array_keys(self::OPERATING)])
            ->mapWithKeys(fn (string $key) => [$key => (float) ($mni[$cra->id][$key] ?? 0) / self::WORKING_DAYS / $products])
            ->all()])->all();
    }

    /**
     * One product card from its counted figures, the CRA's per-product shares and the month's % Projected Returns.
     *
     * @param  array<string, int|float>  $counted
     * @param  array<string, float>  $shares
     * @return array<string, int|float|null>
     */
    private static function statement(array $counted, array $shares, ?float $returnsPct, bool $salesOnly = false): array
    {
        if ($salesOnly) {
            $shares = array_map(fn () => 0.0, $shares);
        }
        $returns = $counted['gross'] * ($returnsPct ?? 0) / 100;
        $delivered = $counted['gross'] - $counted['cancelled'] - $returns;
        $grossProfit = $delivered - $shares['tax'] - $counted['product_cost'];

        $selling = [
            'advertising' => 0.0,
            'ads_vat' => 0.0,
            'shipping' => $salesOnly ? 0.0 : $counted['orders_not_canceled'] * self::SHIPPING_PER_ORDER,
            'cod' => $salesOnly ? 0.0 : $delivered * self::COD_RATE,
            'vat_on_cod' => 0.0,
            'fulfillment' => $salesOnly ? 0.0 : $counted['orders_not_canceled'] * self::FULFILLMENT_PER_ORDER,
        ];
        $operating = collect(self::OPERATING)->map(fn (string $label, string $key) => $shares[$key])->all();

        return self::derive([
            ...$counted,
            'returns' => $returns,
            'delivered' => $delivered,
            'tax' => $shares['tax'],
            'gross_profit' => $grossProfit,
            ...$selling,
            'selling' => array_sum($selling),
            ...$operating,
            'operating' => array_sum($operating),
            'net_income' => $grossProfit - array_sum($selling) - array_sum($operating),
        ]);
    }

    /**
     * Each CRA's NET INCOME over $from–$to: their CRA card's NET INCOME on each day, added up (Report Summary).
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, float> cra id => net income
     */
    public function netIncome(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(fn (array $totals) => $totals['net_income'], $this->cardTotals($cras, $from, $to));
    }

    /**
     * Each CRA's card over $from–$to, every day added up: NET INCOME, orders (canceled included) and Gross Sales
     * (Report Summary).
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array{net_income: float, orders: int, gross: float}> cra id => totals
     */
    public function cardTotals(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = $cras->mapWithKeys(fn (User $cra) => [$cra->id => ['net_income' => 0.0, 'orders' => 0, 'gross' => 0.0]])->all();

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            foreach ($this->day($cras, $day)['cras'] as $craId => $statement) {
                $totals[$craId]['net_income'] += (float) $statement['total']['net_income'];
                $totals[$craId]['orders'] += (int) $statement['total']['orders'];
                $totals[$craId]['gross'] += (float) $statement['total']['gross'];
            }
        }

        return $totals;
    }

    /**
     * Each CRA's Product Cost, inquiries and engagements on $day, every product added up, as day() works them out
     * (a day set from the CRD Sales Report sheet takes the sheet's cost), without the rest of the statement: for the
     * retention API, which may ask for many days.
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array{product_cost: float, leads: int, engagements: int}> cra id => figures
     */
    public function costAndReach(Collection $cras, CarbonImmutable $day): array
    {
        $groups = self::inProductOrder(ProductGroups::on($day));
        $groupOf = collect($groups)->flatMap(fn (array $group) => array_fill_keys($group['pages'], $group['slug']));
        $groupNames = collect($groups)->pluck('name', 'slug');
        $figures = $cras->mapWithKeys(fn (User $cra) => [$cra->id => ['product_cost' => 0.0, 'leads' => 0, 'engagements' => 0]])->all();

        foreach ($this->entries($cras, $groupOf->keys()->all(), $day, $day) as $entry) {
            $figures[$entry->user_id]['leads'] += (int) $entry->inquiries;
            $figures[$entry->user_id]['engagements'] += (int) $entry->engagements;
        }

        $sheet = self::productCostOverrides()[$day->toDateString()] ?? null;
        if ($sheet !== null) {
            foreach ($cras as $cra) {
                foreach ($groups as $group) {
                    $figures[$cra->id]['product_cost'] += (float) ($sheet[(string) $cra->display_name][self::productKey($group['name']) ?? $group['slug']] ?? 0);
                }
            }

            return $figures;
        }

        $orders = $this->pageOrders->forDay($cras, $groupOf->keys()->all(), $day)['orders'];
        $costs = $orders->isEmpty() ? [] : $this->productCosts($orders->mapWithKeys(fn (array $order) => [$order['id'] => $groupNames[$groupOf[$order['page']]]])->all(), $day);
        foreach ($orders as $order) {
            $figures[$order['cra']]['product_cost'] += $costs[$order['id']] ?? 0;
        }

        return $figures;
    }

    /**
     * Each CRA's orders over $from–$to as day() counts them, every product added up, split by each order's status now
     * (Actual Income): orders (canceled included), Gross Sales, Cancelled (Canceled or Waiting for goods), Returns/Returning
     * (Returning or Returned), Delivered, Fulfilled (the rest: on their way, not delivered yet) and Product Cost (a day
     * set from the CRD Sales Report sheet takes the sheet's). A CRA disabled on or before a day doesn't count that day.
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array{orders: int, gross: float, cancelled: float, returns: float, delivered: float, fulfilled: float, product_cost: float}> cra id => figures
     */
    public function orderFigures(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $figures = $cras->mapWithKeys(fn (User $cra) => [$cra->id => [
            'orders' => 0, 'gross' => 0.0, 'cancelled' => 0.0, 'returns' => 0.0, 'delivered' => 0.0, 'fulfilled' => 0.0, 'product_cost' => 0.0,
        ]])->all();

        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $active = $cras->filter(fn (User $cra) => $cra->wasActiveOn($day))->values();
            if ($active->isEmpty()) {
                continue;
            }
            $groups = self::inProductOrder(ProductGroups::on($day));
            $groupOf = collect($groups)->flatMap(fn (array $group) => array_fill_keys($group['pages'], $group['slug']));
            $groupNames = collect($groups)->pluck('name', 'slug');
            $orders = $this->pageOrders->forDay($active, $groupOf->keys()->all(), $day)['orders'];
            $sheet = self::productCostOverrides()[$day->toDateString()] ?? null;
            $costs = $sheet !== null || $orders->isEmpty() ? [] : $this->productCosts($orders->mapWithKeys(fn (array $order) => [$order['id'] => $groupNames[$groupOf[$order['page']]]])->all(), $day);

            foreach ($orders as $order) {
                $card = &$figures[$order['cra']];
                $card['orders']++;
                $card['gross'] += $order['sales'];
                $card[match (true) {
                    in_array($order['status'], PancakeOrder::CANCELLED_OR_WAITING_STATUSES, true) => 'cancelled',
                    in_array($order['status'], PancakeOrder::RETURN_STATUSES, true) => 'returns',
                    $order['status'] === PancakeOrder::DELIVERED => 'delivered',
                    default => 'fulfilled',
                }] += $order['sales'];
                $card['product_cost'] += $costs[$order['id']] ?? 0;
                unset($card);
            }

            if ($sheet !== null) {
                foreach ($active as $cra) {
                    foreach ($groups as $group) {
                        $figures[$cra->id]['product_cost'] += (float) ($sheet[(string) $cra->display_name][self::productKey($group['name']) ?? $group['slug']] ?? 0);
                    }
                }
            }
        }

        return $figures;
    }

    /**
     * Each CRA's total leads/inquiries and engagements over $from–$to, every product added up (Report Summary).
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array{leads: int, engagements: int}> cra id => totals
     */
    public function reach(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $pages = collect(ProductGroups::all())->pluck('pages')->flatten()->all();
        $totals = $cras->mapWithKeys(fn (User $cra) => [$cra->id => ['leads' => 0, 'engagements' => 0]])->all();

        foreach ($this->entries($cras, $pages, $from, $to) as $entry) {
            $totals[$entry->user_id]['leads'] += (int) $entry->inquiries;
            $totals[$entry->user_id]['engagements'] += (int) $entry->engagements;
        }

        return $totals;
    }

    /**
     * The CRAs' PC Report Total Inquiries / Total Engagement on $pages from $from to $to.
     *
     * @param  Collection<int, User>  $cras
     * @param  list<string>  $pages
     * @return Collection<int, PcReportEntry>
     */
    private function entries(Collection $cras, array $pages, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return PcReportEntry::whereIn('user_id', $cras->pluck('id'))->whereIn('page', $pages)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->get(['user_id', 'page', 'inquiries', 'engagements']);
    }

    /**
     * Add up statements (a CRA's products, or the CRAs) and work the rates out again from the totals.
     *
     * @param  iterable<array<string, int|float|null>>  $statements
     * @return array<string, int|float|null>
     */
    private static function sum(iterable $statements): array
    {
        $keys = [...self::COUNTED, ...array_values(array_filter(array_column(self::LINES, 2)))];
        $total = array_fill_keys(array_unique($keys), 0);
        foreach ($statements as $statement) {
            foreach (array_keys($total) as $key) {
                $total[$key] += $statement[$key];
            }
        }

        return self::derive($total);
    }

    /**
     * Add the conversion rate (orders ÷ engagements) and AOV (Gross Sales ÷ orders); null when there is nothing to divide by.
     *
     * @param  array<string, int|float>  $figures
     * @return array<string, int|float|null>
     */
    private static function derive(array $figures): array
    {
        return [
            ...$figures,
            'conversion' => $figures['engagements'] ? $figures['orders'] / $figures['engagements'] : null,
            'aov' => $figures['orders'] ? $figures['gross'] / $figures['orders'] : null,
        ];
    }
}
