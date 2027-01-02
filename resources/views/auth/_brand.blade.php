{{-- The CRD logo with its running shine, and "Customer Retention Department". --}}
@php($letters = '<path d="M98,14 H50 A36,36 0 0 0 50,86 H70"/><path d="M86,14 V92.5"/><path d="M86,30 H110 A15.5,15.5 0 0 1 110,61 H86"/><path d="M144,40 V86 H150 A36,36 0 0 0 150,14 H122"/>')
<svg class="login-logo" viewBox="0 0 200 100" role="img" aria-label="CRD logo">
    <defs>
        <linearGradient id="crd-gold" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffd95c"/><stop offset=".55" stop-color="#ffc21a"/><stop offset="1" stop-color="#e0a800"/></linearGradient>
        <linearGradient id="crd-shine" x1="-60" y1="0" x2="0" y2="0" gradientUnits="userSpaceOnUse">
            <animate attributeName="x1" values="-60;200;200" keyTimes="0;.45;1" dur="5s" repeatCount="indefinite"/>
            <animate attributeName="x2" values="0;260;260" keyTimes="0;.45;1" dur="5s" repeatCount="indefinite"/>
            <stop offset="0" stop-color="#ffffff" stop-opacity="0"/><stop offset=".5" stop-color="#ffffff" stop-opacity=".85"/><stop offset="1" stop-color="#ffffff" stop-opacity="0"/>
        </linearGradient>
    </defs>
    <g fill="none" stroke="url(#crd-gold)" stroke-width="13" stroke-linejoin="round">{!! $letters !!}</g>
    <path d="M98,61 H112.5 L140,92.5 H125.5 Z" fill="url(#crd-gold)"/>
    <g class="login-shine" fill="none" stroke="url(#crd-shine)" stroke-width="13" stroke-linejoin="round">{!! $letters !!}<path d="M98,61 H112.5 L140,92.5 H125.5 Z" fill="url(#crd-shine)" stroke="none"/></g>
</svg>

<p class="login-title"><span>Customer</span> <b>Retention</b></p>
<p class="login-department"><i aria-hidden="true"></i><span>Department</span><i aria-hidden="true"></i></p>
