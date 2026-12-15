<span class="product-service-strip__icon" aria-hidden="true">
    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false">
        @switch($serviceIcon)
            @case('delivery')
                <path d="M3 5h11v12H3zM14 9h4l3 4v4h-7M3 17h2m4 0h6m4 0h2"/>
                <circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>
                @break
            @case('installation')
                <path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.8-3.8a6 6 0 0 1-7.9 7.9l-6.9 6.9a2.1 2.1 0 0 1-3-3l6.9-6.9a6 6 0 0 1 7.9-7.9Z"/>
                @break
            @case('warranty')
                <path d="m12 3 8 3v5c0 5-8 10-8 10S4 16 4 11V6l8-3Z"/>
                <path d="m8.5 11.5 2.5 2.5 4.5-5"/>
                @break
        @endswitch
    </svg>
</span>
