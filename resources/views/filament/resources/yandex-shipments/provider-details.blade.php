<div class="space-y-3">
@if(isset($message))<p>{{ $message }}</p>@endif
@if(isset($contact))<p>Телефон: {{ $contact['phone'] }}</p>@if($contact['ext'])<p>Добавочный: {{ $contact['ext'] }}</p>@endif<p>Номер действует ограниченное время. При замене курьера запросите его заново.</p>@endif
@if(isset($confirmation))<p class="text-3xl font-semibold">{{ $confirmation['code'] }}</p><p>Осталось попыток: {{ $confirmation['attempts'] }}</p>@endif
</div>