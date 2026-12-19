{{-- How long a customer has waited on their CRA, in minutes of her shift (HandOverClock): grey, gold once her bell rings
     again, red once overdue (her supervisor sees it). Needs $minutes. --}}
@php($clockState = \App\Services\HandOverClock::state($minutes))
<span @class([
    'inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-px text-[0.6875rem] font-bold whitespace-nowrap',
    'bg-canvas text-muted' => $clockState === 'ok',
    'bg-[#fff1c2] text-[#6b4e00]' => $clockState === 'soon',
    'bg-[#b42318] text-white' => $clockState === 'late',
]) title="Waiting {{ \App\Services\HandOverClock::label($minutes) }} of the CRA's shift">
    {{ \App\Services\HandOverClock::label($minutes) }}@if ($clockState === 'late') · Overdue @endif
</span>
