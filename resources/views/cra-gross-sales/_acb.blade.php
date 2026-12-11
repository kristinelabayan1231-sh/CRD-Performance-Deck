{{-- An ACB cell (a CRA's, TOTAL's or the leadership's): — without any month counted, red below zero. --}}
<td @class([$class, 'py-2.5 text-center whitespace-nowrap', 'text-coral-700' => $value !== null && $value < 0])>
    {!! $value === null ? '<span class="text-muted/60">—</span>' : e(number_format($value, 2)) !!}
</td>
