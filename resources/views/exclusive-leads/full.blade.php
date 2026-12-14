{{-- One list (Pending, with the follow-up tabs, or Catered) in full, shown in the tracker's expand pop-up, as in the Segmentation Tracker. --}}
<x-layouts.bare :title="match ($show) { 'processed' => 'Catered', 'claimed' => 'Claimed', default => 'Pending' }">
    @php($lockAssignee = true)
    @if ($show === 'unprocessed')
        @include('segmentation._pending-lists', ['pendingEmpty' => 'Nothing pending for this filter.'])
    @elseif ($show === 'claimed')
        @include('segmentation._section', ['id' => 'claimed', 'title' => 'Claimed', 'accent' => 'brand', 'icon' => 'users', 'hint' => 'Customers this CRA claimed, from any day.', 'empty' => 'No claimed customers for this filter.'])
    @else
        @include('segmentation._section', ['id' => 'processed', 'title' => 'Catered', 'hint' => 'Status or contact date set, or marked as catered. Right-click a row to unmark it.', 'empty' => 'No catered customers for this filter yet.'])
    @endif

    @include('segmentation._note-dialog')
    @include('segmentation._recording-dialog')
    @include('segmentation._spiels-panel', ['rowOpen' => false])

    <div data-x-scrollbar hidden class="x-scrollbar fixed bottom-0 z-30 overflow-x-auto overflow-y-hidden border-t border-line bg-white">
        <div data-x-scrollbar-width class="h-px"></div>
    </div>
</x-layouts.bare>
