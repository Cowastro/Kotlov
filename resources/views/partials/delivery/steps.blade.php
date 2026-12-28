<ol class="order-steps">
    @foreach ($steps as [$icon, $title, $description])
        <li>
            <div class="delivery-step__icon">
                @svg('heroicon-o-'.$icon, '', ['aria-hidden' => 'true'])
            </div>
            <strong>{{ $title }}</strong>
            <span>{{ $description }}</span>
        </li>
    @endforeach
</ol>
