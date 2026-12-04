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

            {{-- The AI follow-up agent: her switch and shift (managers change them), and today's work --}}
            @php($aiShift = \App\Support\SmsAiSettings::shiftOf($cra))
            @php($aiTracker = \App\Support\SmsAiSettings::trackerOf($cra))
            @php($aiWorks = \App\Support\SmsAiSettings::worksFor($cra))
            @php($todayStart = \App\Support\SmsSettings::now()->startOfDay()->utc())
            @php($aiToday = ['follow-ups sent' => \App\Support\SmsSettings::sentToday($cra->id), 'replies' => \App\Models\SmsReply::where('user_id', $cra->id)->where('received_at', '>=', $todayStart)->count(), 'answered by AI' => \App\Models\SmsMessage::where('phone_user_id', $cra->id)->where('is_ai', true)->where('sent_at', '>=', $todayStart)->count(), 'waiting for '.$cra->smsName() => \App\Models\SmsReply::where('user_id', $cra->id)->needsAnswer()->whereNotNull('ai_category')->count()])
            <section aria-label="AI follow-up agent" class="space-y-4 rounded-xl border border-line bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="flex-1 text-base font-semibold">AI follow-up agent</h2>
                    <span @class(['rounded-full px-2.5 py-1 text-xs font-semibold', 'bg-teal/15 text-teal-700' => $aiWorks, 'border border-line text-muted' => ! $aiWorks])>
                        {{ $aiWorks ? 'On' : 'Off' }}{{ $aiWorks ? ' · '.($aiTracker === 'exclusive' ? 'Exclusive' : 'Segmentation').' Lead Tracker' : '' }}
                    </span>
                </div>
                <p class="text-sm text-muted">
                    While it's on, the AI sends {{ $isOwn ? 'your' : $cra->displayName()."'s" }} product follow-ups during the shift
                    ({{ \App\Support\SmsAiSettings::timeLabel($aiShift['from']) }}–{{ \App\Support\SmsAiSettings::timeLabel($aiShift['until']) }}, not on days off), a random 2–5 minutes apart,
                    and answers replies {{ \App\Support\SmsAiSettings::timeLabel(config('sms_ai.reply_from')) }}–{{ \App\Support\SmsAiSettings::timeLabel(config('sms_ai.reply_until')) }} signed "{{ $cra->smsName() }}".
                    It replaces the automatic texts below.
                    @unless (\App\Support\SmsAiSettings::trackerOn($aiTracker)) <span class="font-semibold text-ink">The AI agent is off for the {{ $aiTracker === 'exclusive' ? 'Exclusive' : 'Segmentation' }} Lead Tracker in Settings → SMS Reminders.</span> @endunless
                    @unless (\App\Support\SmsAiSettings::hasKey()) <span class="font-semibold text-ink">No Claude API key yet.</span> @endunless
                </p>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach ($aiToday as $label => $count)
                        <div><dt class="text-xs text-muted">{{ ucfirst($label) }} today</dt><dd class="text-2xl font-bold tabular-nums">{{ number_format($count) }}</dd></div>
                    @endforeach
                </dl>
                @can('sms_reminders.manage')
                    <form method="POST" action="{{ route('sms-reminders.ai-agent.update', $cra) }}" class="flex flex-wrap items-end gap-4 border-t border-line pt-4">
                        @csrf @method('PUT')
                        <label class="flex h-10 items-center gap-2.5 text-sm font-semibold">
                            <input type="hidden" name="enabled" value="0">
                            <input type="checkbox" name="enabled" value="1" @checked($cra->sms_ai_enabled) class="size-4.5 rounded accent-brand-600">
                            AI agent on for {{ $cra->displayName() }}
                        </label>
                        <label class="flex flex-col gap-1.5 text-sm font-semibold">Shift starts
                            <input type="time" name="shift_start" value="{{ $aiShift['from'] }}" required class="{{ $control }} font-normal">
                        </label>
                        <label class="flex flex-col gap-1.5 text-sm font-semibold">Shift ends
                            <input type="time" name="shift_end" value="{{ $aiShift['until'] }}" required class="{{ $control }} font-normal">
                        </label>
                        <button type="submit" class="h-10 rounded-lg bg-ink px-5 text-sm font-semibold text-white hover:bg-black">Save</button>
                    </form>
                @endcan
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
