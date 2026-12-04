<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\SmsTemplate;
use App\Services\LeadGenerator;
use App\Services\RestockReminders;
use App\Services\SmsAiAgent;
use App\Support\SmsSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * Conversations → Simulation (super admin only): a made-up chat with the AI follow-up agent. Pick the CRA, the product
 * and its follow-up text (one of the CRA's follow-up templates, or typed), then type as the customer and see what the AI
 * answers and how it sorts them; Create order adds a new POS order to what the AI knows. Nothing is sent or saved but
 * each AI call's cost (it counts toward the monthly limit). The chat lives in the session.
 */
class SmsAiSimulationController extends Controller
{
    private const KEY = 'sms_ai.simulation';

    public function index(Request $request): View
    {
        $this->authorizeSuperAdmin($request);
        $simulation = $request->session()->get(self::KEY);
        $cras = LeadGenerator::cras();

        return view('sms-reminders.simulation', [
            'simulation' => $simulation,
            'cras' => $cras,
            'products' => Product::crd()->orderBy('name')->get(['id', 'name']),
            'templates' => SmsTemplate::with('product')->where('purpose', SmsTemplate::FOLLOW_UP)->where('is_active', true)
                ->whereIn('user_id', $cras->pluck('id'))->orderBy('name')->get(),
            'labels' => SmsAiAgent::labels(),
        ]);
    }

    /**
     * Start a new chat: the follow-up text goes out first, filled in for the customer.
     */
    public function start(Request $request, RestockReminders $reminders): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $data = $request->validate([
            'cra_id' => ['required', 'integer'],
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'customer_name' => ['required', 'string', 'max:80'],
            'sms_template_id' => ['nullable', 'integer', 'exists:sms_templates,id'],
            'body' => ['nullable', 'required_without:sms_template_id', 'string', 'max:480'],
        ]);
        $cra = LeadGenerator::cras()->firstWhere('id', (int) $data['cra_id']);
        abort_unless($cra !== null, 422, 'Pick an active CRA.');

        $product = Product::findOrFail($data['product_id']);
        $runOut = SmsSettings::now()->addDays(3);
        $text = new RestockReminder(['customer_name' => $data['customer_name'], 'product_id' => $product->id, 'products' => $product->name,
            'covers' => [['product_id' => $product->id, 'name' => $product->name, 'run_out_on' => $runOut->toDateString()]], 'run_out_on' => $runOut->toDateString()]);
        $body = filled($data['sms_template_id'] ?? null) ? SmsTemplate::findOrFail($data['sms_template_id'])->body : $data['body'];

        $request->session()->put(self::KEY, [
            'cra_id' => $cra->id,
            'cra_name' => $cra->smsName(),
            'product_id' => $product->id,
            'product' => $product->name,
            'customer_name' => $data['customer_name'],
            'first_name' => $text->firstName(),
            'ordered' => false,
            'lines' => [['from' => 'CRA', 'body' => $reminders->fill($body, $text, $cra), 'at' => SmsSettings::now()->format('M j, g:i A'), 'meta' => 'Follow-up template']],
        ]);

        return redirect()->route('sms-reminders.simulation.index');
    }

    /**
     * The customer's text, and the AI's answer to it.
     */
    public function message(Request $request, SmsAiAgent $agent): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $data = $request->validate(['body' => ['required', 'string', 'max:480']]);
        $simulation = $request->session()->get(self::KEY);
        abort_unless(is_array($simulation), 422, 'Start a simulation first.');

        $now = SmsSettings::now()->format('M j, g:i A');
        $simulation['lines'][] = ['from' => 'Customer', 'body' => $data['body'], 'at' => $now, 'meta' => null];
        $cra = LeadGenerator::cras()->firstWhere('id', $simulation['cra_id']);

        try {
            $decision = $agent->simulate([
                'cra' => $cra, 'first_name' => $simulation['first_name'], 'products' => [$simulation['product']],
                'lines' => array_map(fn (array $line) => ['from' => $line['from'], 'body' => $line['body'], 'at' => $line['at']],
                    array_values(array_filter($simulation['lines'], fn (array $line) => $line['from'] !== 'Event'))),
                'ordered' => $simulation['ordered'],
            ]);
        } catch (Throwable $e) {
            report($e);
            $request->session()->put(self::KEY, $simulation);

            return back()->withErrors(['body' => 'The AI couldn\'t answer: '.$e->getMessage()]);
        }

        $sorted = 'AI sorted: '.$decision['label'].($decision['order'] ? ' · '.$decision['order'] : '')
            .($decision['follow_up_on'] ? ' · next follow-up '.$decision['follow_up_on'] : '').($decision['waits_for_cra'] ? ' · waits for the CRA' : '');
        $simulation['lines'][] = ['from' => 'Event', 'body' => $sorted, 'at' => $now, 'meta' => $decision['summary']];
        if ($decision['reply']) {
            $simulation['lines'][] = ['from' => 'CRA (AI)', 'body' => $decision['reply'], 'at' => $now, 'meta' => 'AI'];
        }
        $request->session()->put(self::KEY, $simulation);

        return redirect()->route('sms-reminders.simulation.index');
    }

    /**
     * The customer's order is created in POS: the AI knows it from the next text (follow-ups would stop).
     */
    public function order(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $simulation = $request->session()->get(self::KEY);
        abort_unless(is_array($simulation), 422, 'Start a simulation first.');

        $simulation['ordered'] = true;
        $simulation['lines'][] = ['from' => 'Event', 'body' => 'Order created in POS · '.$simulation['product'].' · the remaining follow-ups stop', 'at' => SmsSettings::now()->format('M j, g:i A'), 'meta' => null];
        $request->session()->put(self::KEY, $simulation);

        return redirect()->route('sms-reminders.simulation.index');
    }

    public function reset(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $request->session()->forget(self::KEY);

        return redirect()->route('sms-reminders.simulation.index');
    }

    private function authorizeSuperAdmin(Request $request): void
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
    }
}
