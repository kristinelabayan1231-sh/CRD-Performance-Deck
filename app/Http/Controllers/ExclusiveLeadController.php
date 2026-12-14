<?php

namespace App\Http\Controllers;

use App\Models\ExclusiveFsaAccount;
use App\Models\ExclusiveLeadLimit;
use App\Models\Lead;
use App\Models\PancakeReservation;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\LeadFollowUps;
use App\Services\LeadGenerator;
use App\Support\ExclusiveLimits;
use App\Support\WorkingDate;
use App\Support\XlsxFile;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The Exclusive Lead Tracker page: an exclusive CRA's daily list (same table, filters and Pending full view as the
 * Segmentation Tracker) with the month's goals. Settings (transfer a CRA in or out) are in ExclusiveLeadSettingController.
 */
class ExclusiveLeadController extends Controller
{
    private const PER_PAGE = 30;

    private const FULL_PER_PAGE = 50;

    /** Why a lead is on the list, in the words the CRA uses. */
    /** The Month view's list shows this many of the month's leads at first, then this many more per click. */
    public const MONTH_LIST_FIRST = 1000;

    public const MONTH_LIST_STEP = 500;

    public const SOURCE_LABELS = [
        ExclusiveLeads::LEFTOVER => 'Leftover',
        ExclusiveLeads::TAGGED => 'Tagged',
        ExclusiveLeads::SHARED => "Free buddy's customer",
        ExclusiveLeads::PAGE => 'Old page customer',
        ExclusiveLeads::HIGH_VALUE => 'High AOV / VIP',
        ExclusiveLeads::HANDLED => 'Handled twice',
        ExclusiveLeads::FSA => "FSA's customer",
        ExclusiveLeads::RANDOM => 'Random',
        ExclusiveLeads::POS => 'POS sale',
    ];

    public function index(Request $request, ExclusiveLeads $exclusive): View
    {
        $user = $request->user();
        $today = WorkingDate::realToday();
        $canViewAll = $user->can('exclusive_leads.view_all');
        $canManageSettings = $user->can('exclusive_leads.manage');
        $canSetLimits = $user->can('exclusive_leads.limits');

        // Every exclusive CRA's list opens for everyone; a CRA only views another CRA's (isViewOnly).
        $exclusiveCras = $this->exclusiveCras();
        $visibleCras = $exclusiveCras;

        $filters = $request->validate([
            'cra' => ['nullable', 'integer'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            // A date range (both ends, any order): the real days from–to.
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', Rule::in(array_keys(Lead::TYPES))],
            'product' => ['nullable', 'string', 'max:255'],
            'show' => ['nullable', Rule::in(['all', 'unprocessed', 'processed', 'claimed'])],
            'full' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', Rule::in(['day', 'month'])],
            // Month view's list: how many of the month's leads to show (MONTH_LIST_FIRST, then MONTH_LIST_STEP more at a time).
            'shown' => ['nullable', 'integer', 'min:1', 'max:20000'],
        ]);
        $show = $filters['show'] ?? 'all';
        $search = trim((string) ($filters['q'] ?? '')) ?: null;
        $wholeMonth = ! $search && ($filters['view'] ?? 'day') === 'month';

        $cra = $visibleCras->firstWhere('id', (int) ($filters['cra'] ?? 0)) ?? $visibleCras->firstWhere('id', $user->id) ?? $visibleCras->first();

        $data = [
            'cra' => $cra,
            'readOnly' => $cra !== null && $this->isViewOnly($user, $cra),
            'cras' => $visibleCras,
            'canViewAll' => $canViewAll,
            'canManageSettings' => $canManageSettings,
            'settingsCras' => $settingsCras = $canManageSettings ? $this->settingsCras($exclusiveCras) : null,
            // Buddy system: managers see every CRA's; an active CRA handles only their own.
            'buddyCras' => $settingsCras ?? ($user->is_active && $user->role?->slug === Role::CRA ? $this->settingsCras($exclusiveCras, $user) : null),
            'canSetLimits' => $canSetLimits,
            'limitsNow' => ExclusiveLimits::on($today),
            'limitChanges' => $canSetLimits
                ? ExclusiveLeadLimit::whereDate('effective_from', '>=', $today->startOfMonth())->with('setter')->orderBy('effective_from')->get()
                : collect(),
            'today' => $today,
        ];

        if (! $cra) {
            return view('exclusive-leads.index', $data + ['month' => null]);
        }

        // The page is by real date, when she worked; each day's leads are from its paired lead day (WorkingDate).
        // The month and day: a date picks its month; never past today, never before the transfer.
        $date = isset($filters['date']) ? CarbonImmutable::parse($filters['date']) : null;
        $range = null;
        if (! empty($filters['from']) && ! empty($filters['to'])) {
            [$rangeFrom, $rangeTo] = collect([CarbonImmutable::parse($filters['from']), CarbonImmutable::parse($filters['to'])])->sort()->values()->all();
            $date = $rangeFrom;
            $range = $rangeFrom->equalTo($rangeTo) ? null : [$rangeFrom, $rangeTo];
        }
        $month = $date ?? (isset($filters['month']) ? CarbonImmutable::parse($filters['month'].'-01') : $today);
        $first = WorkingDate::realDayFor($cra->exclusive_from)->startOfDay();
        $month = $month->startOfMonth()->max($first->startOfMonth());
        $metrics = $exclusive->month($cra, $month);

        $lastDay = $month->endOfMonth()->startOfDay()->min($today);
        $day = ($date ?? ($month->isSameMonth($today) ? $today : $lastDay))->startOfDay()->min($lastDay);
        $day = $day->max($month->max($first));
        $leadDay = WorkingDate::leadDayFor($day);

        // A search looks through all of the CRA's days; a range or the whole month through those days' lists; otherwise the day picked.
        $wholeMonth = $wholeMonth && $range === null;
        $listedBetween = $range ?? ($wholeMonth ? [$month->startOfMonth(), $month->endOfMonth()->startOfDay()] : null);
        $listing = $search === null && $listedBetween !== null;
        $scope = match (true) {
            $search !== null => $exclusive->search($cra, $search),
            $wholeMonth => $exclusive->monthLeads($cra, $month),
            $listing => $exclusive->leadsBetween($cra, ...$listedBetween),
            default => $exclusive->leadsFor($cra, $leadDay),
        };
        $listDetails = $listing ? $exclusive->listDetailsBetween($cra, ...$listedBetween) : null;
        $upcoming = $wholeMonth ? $exclusive->upcomingSources($cra, $month) : [];
        $this->listOrder($this->narrowed($scope, $filters)->with(['assignee', 'notesAuthor', 'callRecordings', 'attempts.user']), $cra)
            ->orderByDesc('listed_on');

        $full = $request->boolean('full') && $show !== 'all';
        $perPage = $full ? self::FULL_PER_PAGE : self::PER_PAGE;
        $unprocessed = in_array($show, ['all', 'unprocessed'], true) ? (clone $scope)->unprocessed()->paginate($perPage)->withQueryString() : null;
        $processed = in_array($show, ['all', 'processed'], true) ? (clone $scope)->processed()->paginate($perPage, ['*'], 'processed_page')->withQueryString() : null;
        // Claimed: the customers the CRA claimed, from any day (the day, range and month don't narrow it; a search does).
        $claimed = null;
        $claimedLeads = [];
        if (in_array($show, ['all', 'claimed'], true)) {
            ['leads' => $claimedScope, 'claims' => $claimedLeads] = $exclusive->claimed($cra);
            $claimed = $this->narrowed($claimedScope, $filters)->when($search, fn (Builder $q, string $term) => $q->search($term))
                ->with(['assignee', 'notesAuthor', 'callRecordings', 'attempts.user'])->orderByDesc('delivered_date')->orderBy('customer_name')
                ->paginate($perPage, ['*'], 'claimed_page')->withQueryString();
        }

        $shared = $data + [
            'search' => $search,
            'wholeMonth' => $wholeMonth,
            'range' => $search === null ? $range : null,
            'filters' => [
                'q' => $search,
                'cra' => (string) $cra->id,
                'type' => $filters['type'] ?? null,
                'product' => $filters['product'] ?? null,
                'month' => $month->format('Y-m'),
                'date' => $range === null ? $day->toDateString() : null,
                'from' => $range === null ? null : $range[0]->toDateString(),
                'to' => $range === null ? null : $range[1]->toDateString(),
                'view' => $wholeMonth ? 'month' : null,
            ],
            'products' => Product::crd()->orderBy('name')->pluck('name'),
            'listedDays' => $listDetails['days'] ?? null,
            'taggedCustomers' => $exclusive->taggedCustomers($cra),
            'exclusiveTag' => $cra->exclusiveTag(),
            'upcomingCount' => count($upcoming),
            'sources' => isset($listDetails) ? $listDetails['sources'] + $upcoming : ($search ? $exclusive->latestSources($cra) : $exclusive->sourcesFor($cra, $leadDay)),
            'allPhonesUrl' => route('exclusive-leads.phones', $wholeList = array_filter(['cra' => $cra->id, 'month' => $month->format('Y-m'), 'type' => $filters['type'] ?? null, 'product' => $filters['product'] ?? null])),
            'exportUrl' => $data['readOnly'] ? null : route('exclusive-leads.export', $wholeList),
            'canManage' => $user->can('segmentation.manage'),
            // Supervisors, this month: the leads held for her days ahead, and Load more.
            'holding' => $canManageSettings && $month->isSameMonth($today) ? $exclusive->holding($cra, Lead::today()) : null,
            'canTransfer' => false,
            'statuses' => config('segmentation.statuses'),
            'optionalColumns' => config('segmentation.optional_columns'),
            'day' => $day,
            'leadDay' => WorkingDate::lagDays() > 0 ? $leadDay : null,
            'show' => $show,
            'claimedLeads' => $claimedLeads,
            // Month view: the month's whole list under the calendar and goals, the first MONTH_LIST_FIRST at once.
            'monthList' => $request->query('goals') === 'month' && $search === null
                ? $this->monthPreview($exclusive, $cra, $month, max(self::MONTH_LIST_FIRST, (int) ($filters['shown'] ?? 0)), $filters)
                : null,
        ];

        if ($full) {
            return view('exclusive-leads.full', $shared + [
                'leads' => $unprocessed ?? $processed ?? $claimed,
                ...($show === 'unprocessed' ? $this->followUps($cra, $filters) : []),
            ]);
        }

        $dayMetrics = collect($metrics['days'])->firstWhere('date', $day->toDateString());

        return view('exclusive-leads.index', $shared + [
            'month' => $month,
            'metrics' => $metrics,
            'dayMetrics' => $dayMetrics,
            'quotaNote' => $this->quotaNote($metrics),
            'unprocessed' => $unprocessed,
            'processed' => $processed,
            'claimed' => $claimed,
            'prevMonth' => $month->subMonth()->format('Y-m'),
            'nextMonth' => $month->addMonth()->startOfMonth()->lessThanOrEqualTo($today) ? $month->addMonth()->format('Y-m') : null,
            'canPrev' => $month->startOfMonth()->greaterThan($first->startOfMonth()),
        ]);
    }

    /**
     * The month's whole list as an Excel file: every lead on the CRA's lists so far, each once, Pending and Catered
     * together, in the order of the Whole month view. It keeps the Type and Product picked.
     */
    /**
     * Load more: hold the next ExclusiveLeads::holdStep() pool leads for the exclusive CRA's days ahead.
     */
    public function hold(User $cra, ExclusiveLeads $exclusive): RedirectResponse
    {
        abort_unless($this->exclusiveCras()->contains('id', $cra->id), 404);

        $held = $exclusive->holdMore($cra, Lead::today(), ExclusiveLeads::holdStep());

        return back()->with('status', match (true) {
            $held === null => "{$cra->displayName()}'s list is being built right now. Try again in a minute.",
            $held === 0 => "No more leads to hold for {$cra->displayName()}: the month's target is reached or none qualify.",
            default => number_format($held)." more leads held for {$cra->displayName()}'s days ahead.",
        });
    }

    public function export(Request $request, ExclusiveLeads $exclusive): BinaryFileResponse
    {
        ['cra' => $cra, 'month' => $month, 'leads' => $list] = $this->monthList($request, $exclusive);
        abort_if($this->isViewOnly($request->user(), $cra), 403, 'You can only view this list.');
        $details = $exclusive->listDetailsBetween($cra, $month->startOfMonth(), $month->endOfMonth()->startOfDay());
        $upcoming = $exclusive->upcomingSources($cra, $month);
        $taggedCustomers = $exclusive->taggedCustomers($cra);
        $tagName = $cra->exclusiveTag()['name'] ?? null;

        $leads = $list->with('assignee')
            ->lazy(1000)
            ->map(function (Lead $lead) use ($details, $upcoming, $taggedCustomers, $tagName) {
                $listed = $details['days'][$lead->id] ?? null;
                $source = $details['sources'][$lead->id] ?? $upcoming[$lead->id] ?? null;

                return [
                    $lead->customer_name,
                    $lead->qty,
                    $lead->product_name,
                    (string) $lead->phone_number,
                    $lead->delivered_date,
                    $lead->daysSinceDelivered(),
                    $lead->est_out_of_stock_date,
                    $lead->recommendedReplenishmentDay(),
                    $lead->typeLabel(),
                    $lead->assignee?->displayName(),
                    $listed === null && isset($upcoming[$lead->id]) ? 'Upcoming' : ($lead->isProcessed() ? 'Catered' : 'Pending'),
                    $lead->statusLabel(),
                    self::SOURCE_LABELS[$source] ?? $source,
                    $listed ? CarbonImmutable::parse($listed['last']) : null,
                    $listed['count'] ?? null,
                    isset($taggedCustomers[LeadGenerator::normalizePhone((string) $lead->phone_number)]) ? $tagName : null,
                ];
            });

        $path = XlsxFile::write([
            'Customer Name', 'Qty', 'Product', 'Contact #', 'Delivered Date', 'Days since Delivered', 'Est. Out of Stock',
            'Recommended Replenishment Day', 'Type', 'Assigned to', 'List', 'Status', 'Listed as', 'Last Listed', 'Days on a List', 'Tag',
        ], $leads);

        return response()->download($path, 'exclusive-leads-'.Str::slug($cra->displayName()).'-'.$month->format('Y-m').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /**
     * Every contact number on the month's whole list, each customer once, for pasting into Pancake POS's search.
     */
    public function phones(Request $request, ExclusiveLeads $exclusive): JsonResponse
    {
        $phones = $this->monthList($request, $exclusive)['leads']->pluck('phone_number')
            ->filter()
            ->unique(fn (string $phone) => LeadGenerator::normalizePhone($phone))
            ->values();

        return response()->json(['phones' => $phones]);
    }

    /**
     * The whole list of the month picked, in the order of the Whole month view, for the CRA the viewer may see: every lead
     * on their lists so far, each once, keeping the Type and Product picked.
     *
     * @return array{cra: User, month: CarbonImmutable, leads: Builder<Lead>}
     */
    private function monthList(Request $request, ExclusiveLeads $exclusive): array
    {
        $user = $request->user();
        $filters = $request->validate([
            'cra' => ['nullable', 'integer'],
            'month' => ['nullable', 'date_format:Y-m'],
            'type' => ['nullable', Rule::in(array_keys(Lead::TYPES))],
            'product' => ['nullable', 'string', 'max:255'],
        ]);

        $visibleCras = $this->exclusiveCras();
        $cra = $visibleCras->firstWhere('id', (int) ($filters['cra'] ?? 0)) ?? $visibleCras->firstWhere('id', $user->id) ?? $visibleCras->first();
        abort_unless($cra, 404);

        $requestedMonth = isset($filters['month']) ? CarbonImmutable::parse($filters['month'].'-01') : WorkingDate::realToday();
        $month = $requestedMonth->startOfMonth()->max(WorkingDate::realDayFor($cra->exclusive_from)->startOfMonth());

        return [
            'cra' => $cra,
            'month' => $month,
            'leads' => $this->listOrder($this->narrowed($exclusive->monthLeads($cra, $month), $filters), $cra)
                ->orderByDesc('listed_on')
                ->orderBy('id'),
        ];
    }

    /**
     * A CRA looking at another CRA's list: they see it and can copy its contact numbers, nothing else.
     */
    private function isViewOnly(User $user, User $cra): bool
    {
        return $cra->id !== $user->id && ! $user->can('exclusive_leads.view_all');
    }

    /**
     * Every active CRA on the page, by name.
     *
     * @return Collection<int, User>
     */
    private function exclusiveCras(): Collection
    {
        return app(ExclusiveLeads::class)->cras();
    }

    /**
     * Narrow leads or reservations to the Type and Product picked.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @param  array<string, mixed>  $filters
     * @return TQuery
     */
    private function narrowed(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->where('lead_type', $type))
            ->when($filters['product'] ?? null, fn (Builder $q, string $product) => $q->where('product_name', $product));
    }

    /**
     * The Pending full view's follow-up lists: the CRA's, from any day, including those from before their transfer.
     *
     * @param  array<string, mixed>  $filters
     * @return array{callbacks: LengthAwarePaginator, reactivation: LengthAwarePaginator, reserved: LengthAwarePaginator, pancakeReserved: LengthAwarePaginator}
     */
    private function followUps(User $cra, array $filters): array
    {
        return app(LeadFollowUps::class)->lists(
            $this->narrowed(Lead::query()->where('assigned_to', $cra->id), $filters),
            $this->narrowed(PancakeReservation::query()->where('assigned_to', $cra->id), $filters),
            self::FULL_PER_PAGE,
        );
    }

    /**
     * The month's leads for the Month view, in order: those listed so far (by the day first listed), then those held for
     * the days ahead (Upcoming). Only the first $shown are read in full; Type and Product narrow it as on the list.
     *
     * @param  array<string, mixed>  $filters
     * @return array{total: int, shown: int, rows: list<array{lead: Lead, status: string, source: ?string, listed: ?string, times: int}>}
     */
    private function monthPreview(ExclusiveLeads $exclusive, User $cra, CarbonImmutable $month, int $shown, array $filters): array
    {
        $details = $exclusive->listDetailsBetween($cra, $month->startOfMonth(), $month->endOfMonth()->startOfDay());
        $upcoming = $exclusive->upcomingSources($cra, $month);
        $ids = array_values(array_unique([...array_keys($details['sources']), ...array_keys($upcoming)]));

        // Which of them the Type / Product filter keeps, read light, a thousand at a time.
        $kept = collect($ids)->chunk(1000)->flatMap(fn ($chunk) => Lead::whereIn('id', $chunk->all())
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('lead_type', $type))
            ->when($filters['product'] ?? null, fn ($q, $product) => $q->where('product_name', $product))
            ->pluck('id'))->flip();
        $ids = array_values(array_filter($ids, fn (int $id) => isset($kept[$id])));
        $page = array_slice($ids, 0, $shown);

        $leads = Lead::whereIn('id', $page)->get(['id', 'customer_name', 'phone_number', 'product_name', 'qty', 'qty_unknown', 'lead_type',
            'status', 'contact_date', 'processed_at', 'delivered_date', 'est_out_of_stock_date'])->keyBy('id');

        return [
            'total' => count($ids),
            'shown' => count($page),
            'rows' => collect($page)->filter(fn (int $id) => $leads->has($id))->map(fn (int $id) => [
                'lead' => $leads[$id],
                'status' => ! isset($details['days'][$id]) ? 'Upcoming' : ($leads[$id]->isProcessed() ? 'Catered' : 'Pending'),
                'source' => self::SOURCE_LABELS[$details['sources'][$id] ?? $upcoming[$id] ?? ''] ?? null,
                'listed' => $details['days'][$id]['last'] ?? null,
                'times' => $details['days'][$id]['count'] ?? 0,
            ])->values()->all(),
        ];
    }

    /**
     * Every active CRA with the tracker they work on now, any move planned and their earlier stints (Settings → Which
     * tracker each CRA works on), and each one's POS tag and FSA accounts (set ahead of a move too). With $only, just that CRA
     * (a CRA's own buddy accounts).
     *
     * @param  Collection<int, User>  $exclusiveCras
     * @return array{all: Collection<int, array{cra: User, now: string, next: ?string, history: string}>, current: Collection<int, User>, fsa: Collection<int, Collection<int, ExclusiveFsaAccount>>, sellers: list<string>, today: CarbonImmutable}
     */
    private function settingsCras(Collection $exclusiveCras, ?User $only = null): array
    {
        $today = Lead::today();
        $real = fn (string $leadDay) => WorkingDate::realDayFor(CarbonImmutable::parse($leadDay))->format('M j, Y');
        $cras = $only !== null ? collect([$only]) : LeadGenerator::cras()->sortBy(fn (User $cra) => mb_strtolower($cra->displayName()))->values();

        return [
            'all' => $cras->map(function (User $cra) use ($today, $real) {
                $isExclusive = $cra->isExclusiveOn($today);
                $stints = $cra->exclusiveStints();
                $next = match (true) {
                    $cra->exclusive_from !== null && $cra->exclusive_from->greaterThan($today) => 'Exclusive from '.$real($cra->exclusive_from->toDateString()),
                    $isExclusive && $cra->exclusive_until !== null => 'Segmentation from '.$real($cra->exclusive_until->addDay()->toDateString()),
                    default => null,
                };
                $history = collect($stints)->filter(fn (array $stint) => $stint[0] <= $today->toDateString())
                    ->map(fn (array $stint) => $stint[1] !== null ? 'Exclusive '.$real($stint[0]).' – '.$real($stint[1]) : 'Exclusive since '.$real($stint[0]))->join(' · ');

                return ['cra' => $cra, 'now' => $isExclusive ? 'Exclusive' : 'Segmentation', 'next' => $next, 'history' => $history !== '' ? $history : 'Segmentation Tracker only'];
            }),
            'current' => $exclusiveCras,
            // Each CRA's FSA accounts (ExclusiveFsaCustomers), and the Pancake accounts to pick from.
            'fsa' => ExclusiveFsaAccount::whereIn('user_id', $cras->pluck('id'))->orderByDesc('is_main')->orderBy('seller_name')->get()->groupBy('user_id'),
            'sellers' => rescue(fn () => ExclusiveFsaAccountController::sellerNames(), []),
            'today' => WorkingDate::realToday(),
        ];
    }

    /**
     * The month target against what the days can reach, in words, when they fall short of it.
     *
     * @param  array<string, mixed>  $metrics
     */
    private function quotaNote(array $metrics): ?string
    {
        $planned = $metrics['planned'];

        if ($planned['short_of_target'] === 0) {
            return null;
        }

        $month = CarbonImmutable::parse($metrics['days'][0]['date'])->format('F');

        return $month.' plans '.number_format($planned['leads']).' different leads: '.number_format($metrics['actual']['unique_leads']).' so far, then up to '
            .number_format($metrics['limits']['daily_leads']).' new leads a day.';
    }

    /**
     * The list's order: CRD leads first, then by name. A freshest-first CRA (config exclusive_leads.freshest_first) sees
     * the newest deliveries first instead, with the last_products at the bottom.
     *
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    private function listOrder(Builder $query, User $cra): Builder
    {
        if (! ExclusiveLeads::freshestFirst($cra)) {
            return $query->orderByRaw('lead_type = ? desc', [Lead::TYPE_CRD])->orderBy('customer_name');
        }

        $last = array_keys(ExclusiveLeads::lastProducts());
        if ($last !== []) {
            $query->orderByRaw('case when lower(product_name) in ('.implode(', ', array_fill(0, count($last), '?')).') then 1 else 0 end', $last);
        }

        return $query->orderByDesc('delivered_date')->orderBy('customer_name');
    }
}
