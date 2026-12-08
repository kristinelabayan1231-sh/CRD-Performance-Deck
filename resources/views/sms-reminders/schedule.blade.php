@php
    use App\Support\SmsSettings;

    $control = 'h-10 rounded-lg border border-line bg-white px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none';
@endphp

<x-dynamic-component :component="request()->boolean('embed') ? 'layouts.bare' : 'layouts.app'" title="SMS Schedule">
    <div @class(['space-y-4', 'p-5' => request()->boolean('embed')])>
        {{-- The Exclusive Lead Tracker's own header for an exclusive CRA's texts; nothing inside its Settings (embed) --}}
        @php($exclusiveHeaderCra = auth()->user()->can('exclusive_leads.view') ? \App\Support\SmsSettings::exclusiveCra(auth()->user()) : null)
        @if (request()->boolean('embed'))
        @elseif ($exclusiveHeaderCra)
            @include('exclusive-leads._header', ['headerCra' => $exclusiveHeaderCra, 'tab' => 'none', 'sub' => null])
        @else
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-xl font-semibold">{{ \App\Support\SmsSettings::exclusiveCra(auth()->user()) ? 'Exclusive Lead Tracker' : 'Segmentation Tracker' }} <span class="text-sm font-normal text-muted">· SMS Schedule</span></h1>
                <p class="text-sm text-muted">{{ $isOwn ? 'When your' : ($cra ? 'When '.$cra->displayName()."'s" : 'When a CRA\'s') }} restock texts and follow-ups go out by themselves. Send now still sends right away, inside the sending windows.</p>
            </div>
        </header>
        @include('segmentation._tabs')
        @endif

        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-coral/60 bg-coral/10 px-4 py-3 text-sm text-coral-700">{{ $errors->first() }}</div>
        @endif
        @if (session('status'))
            <div role="status" class="rounded-lg border border-teal/50 bg-teal/10 px-4 py-3 text-sm text-teal-700">{{ session('status') }}</div>
        @endif
        @unless ($enabled)
            <div role="status" class="rounded-lg border border-line bg-white px-4 py-3 text-sm">
                SMS Reminders is <span class="font-semibold">off</span>: no texts go out on any schedule.
                @can('sms_reminders.manage') <a href="{{ route('settings.sms-reminders.index') }}" class="font-semibold text-brand-600 hover:underline">Turn it on in Settings → SMS Reminders</a>. @endcan
            </div>
        @endunless

        @if ($cra)
            @if ($cras->isNotEmpty())
                <form method="GET" action="{{ route('sms-reminders.schedule.index') }}" class="flex flex-col gap-1.5 text-sm font-semibold">
                    <label for="schedule-cra">CRA</label>
                    <select id="schedule-cra" name="cra" onchange="this.form.submit()" class="{{ $control }} w-56 font-normal">
                        @foreach ($cras as $option)
                            <option value="{{ $option->id }}" @selected($cra->is($option))>{{ $option->displayName() }}</option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="h-10 rounded-lg border border-line px-3 text-sm">Show</button></noscript>
                </form>
            @endif

            {{-- The AI follow-up agent: on/off and its hours (every day; the shift only times Ready to order calls), and today's work --}}
            @php($aiShift = \App\Support\SmsAiSettings::shiftOf($cra))
            @php($aiHours = \App\Support\SmsAiSettings::hours())
            @php($aiTracker = \App\Support\SmsAiSettings::trackerOf($cra))
            @php($aiWorks = \App\Support\SmsAiSettings::worksFor($cra))
            @php($todayStart = \App\Support\SmsSettings::now()->startOfDay()->utc())
            @php($aiToday = ['follow-ups sent' => \App\Support\SmsSettings::sentToday($cra->id), 'replies' => \App\Models\SmsReply::where('user_id', $cra->id)->where('received_at', '>=', $todayStart)->count(), 'answered by AI' => \App\Models\SmsMessage::where('phone_user_id', $cra->id)->where('is_ai', true)->where('sent_at', '>=', $todayStart)->count(), 'confirmed by customer' => \App\Models\SmsAiFlow::where('user_id', $cra->id)->where('stage', \App\Models\SmsAiFlow::CONFIRMED)->where('updated_at', '>=', $todayStart)->count(), 'handed to '.$cra->displayName() => \App\Models\SmsAiFlow::where('user_id', $cra->id)->where('stage', \App\Models\SmsAiFlow::HANDED_OVER)->where('updated_at', '>=', $todayStart)->count()])
            <section aria-label="AI follow-up agent" class="space-y-4 rounded-xl border border-line bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="flex-1 text-base font-semibold">AI follow-up agent</h2>
                    <span @class(['rounded-full px-2.5 py-1 text-xs font-semibold', 'bg-teal/15 text-teal-700' => $aiWorks, 'border border-line text-muted' => ! $aiWorks])>
                        {{ $aiWorks ? 'On' : 'Off' }}{{ $aiWorks ? ' · '.($aiTracker === 'exclusive' ? 'Exclusive' : 'Segmentation').' Lead Tracker' : '' }}
                    </span>
                </div>
                <p class="text-sm text-muted">
                    While it's on, the AI sends {{ $isOwn ? 'your' : $cra->displayName()."'s" }} follow-ups and answers replies every day from
                    {{ \App\Support\SmsAiSettings::timeLabel($aiHours['from']) }} to {{ \App\Support\SmsAiSettings::timeLabel($aiHours['until']) }}, a random 2–5 minutes apart,
                    signed "{{ $cra->smsName() }}". Replies that come in after {{ \App\Support\SmsAiSettings::timeLabel($aiHours['until']) }} wait and are answered first at {{ \App\Support\SmsAiSettings::timeLabel($aiHours['from']) }}.
                    When a customer wants to order, it sends the promos in effect, takes their pick, sends the order confirmation and puts the confirmed order in Ready to order for the call.
                    The shift ({{ \App\Support\SmsAiSettings::timeLabel($aiShift['from']) }}–{{ \App\Support\SmsAiSettings::timeLabel($aiShift['until']) }}, set by admins in Settings → SMS Reminders → CRA shifts) no longer limits the AI: it only times the Ready to order calls.
                    @unless (\App\Support\SmsAiSettings::trackerOn($aiTracker)) <span class="font-semibold text-ink">The AI agent is off for the {{ $aiTracker === 'exclusive' ? 'Exclusive' : 'Segmentation' }} Lead Tracker in Settings → SMS Reminders.</span> @endunless
                    @unless (\App\Support\SmsAiSettings::hasKey()) <span class="font-semibold text-ink">No Claude API key yet.</span> @endunless
                </p>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-5">
                    @foreach ($aiToday as $label => $count)
                        <div><dt class="text-xs text-muted">{{ ucfirst($label) }} today</dt><dd class="text-2xl font-bold tabular-nums">{{ number_format($count) }}</dd></div>
                    @endforeach
                </dl>
            </section>

            <section aria-label="Automatic texts" @class(['space-y-4 rounded-xl border border-line bg-white p-5 shadow-sm', 'opacity-60' => $aiWorks])>
                <div>
                    <h2 class="text-base font-semibold">Automatic texts</h2>
                    <p class="text-sm text-muted">
                        Now:
                        <span class="font-semibold text-ink">{{ $cra->sms_auto_send ? SmsSettings::scheduleLabel($cra) : 'Off' }}</span>
                        @if ($cra->sms_auto_send)
                            <span>({{ $schedule['custom'] ? 'own schedule' : 'default schedule' }})</span>
                        @endif
                    </p>
                    @if ($aiWorks)
                        <p class="mt-2 rounded-lg border border-brand-200 bg-brand-50 px-3 py-2 text-sm text-ink">Only a fallback while the AI agent is on: these settings are used if the AI is turned off or can't answer (no API key, spend limit reached).</p>
                    @endif
                </div>
                @include('sms-reminders._schedule-form', [
                    'action' => route('sms-reminders.schedule.update', $isOwn ? [] : ['cra' => $cra->id]),
                    'cra' => $cra,
                    'schedule' => $schedule,
                    'default' => $default,
                    'isOwn' => $isOwn,
                ])
            </section>
        @else
            <p class="rounded-xl border border-line bg-white p-5 text-sm text-muted shadow-sm">No CRA yet.</p>
        @endif
    </div>
</x-dynamic-component>
