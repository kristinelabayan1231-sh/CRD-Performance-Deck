{{-- The sign-in page's glowing gold waves, top left and bottom right (styles: "login" in resources/css/app.css). --}}
@foreach (['top-left', 'bottom-right'] as $corner)
    <svg class="login-wave login-wave-{{ $corner }}" viewBox="0 0 900 620" aria-hidden="true">
        <defs>
            <linearGradient id="wave-{{ $corner }}-a" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffc21a" stop-opacity=".95"/><stop offset=".45" stop-color="#b37a00" stop-opacity=".55"/><stop offset="1" stop-color="#111111" stop-opacity="0"/></linearGradient>
            <linearGradient id="wave-{{ $corner }}-b" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#ffd95c" stop-opacity=".55"/><stop offset="1" stop-color="#ffc21a" stop-opacity="0"/></linearGradient>
            <filter id="wave-{{ $corner }}-glow" x="-20%" y="-20%" width="140%" height="140%"><feGaussianBlur stdDeviation="6"/></filter>
        </defs>
        <g class="login-drift">
            <path d="M0,0 H620 C520,70 400,110 280,122 C160,134 70,190 0,300 Z" fill="url(#wave-{{ $corner }}-a)"/>
            <path d="M0,0 H430 C360,40 260,70 180,80 C100,90 40,130 0,190 Z" fill="url(#wave-{{ $corner }}-b)"/>
            <path d="M0,420 C40,250 150,150 300,128 C450,106 560,60 660,-10" fill="none" stroke="#ffc21a" stroke-width="10" opacity=".35" filter="url(#wave-{{ $corner }}-glow)"/>
            <path d="M0,420 C40,250 150,150 300,128 C450,106 560,60 660,-10" fill="none" stroke="#ffe08a" stroke-width="1.6" opacity=".9"/>
            <path class="login-sheen" d="M0,420 C40,250 150,150 300,128 C450,106 560,60 660,-10" pathLength="100" fill="none" stroke="#fff6d6" stroke-width="3" stroke-linecap="round" stroke-dasharray="10 90"/>
            <path d="M0,560 C70,330 210,220 380,190 C540,162 650,90 760,-10" fill="none" stroke="#ffc21a" stroke-width="1" opacity=".45"/>
            <path class="login-sheen login-sheen-slow" d="M0,560 C70,330 210,220 380,190 C540,162 650,90 760,-10" pathLength="100" fill="none" stroke="#ffe08a" stroke-width="2" stroke-linecap="round" stroke-dasharray="8 92"/>
        </g>
    </svg>
@endforeach
