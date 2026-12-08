@php
    $claims = \Illuminate\Support\Facades\DB::table('crm_mail_thread_claims as claims')
        ->leftJoin('users', 'users.id', '=', 'claims.user_id')
        ->where('claims.thread_id', $getRecord()->id)
        ->orderByDesc('claims.id')
        ->get(['users.name', 'claims.claimed_at']);
@endphp

<div class="space-y-2 text-sm">
    @forelse ($claims as $claim)
        <p>{{ $claim->name ?? 'Удалённый сотрудник' }} · Взял в работу · {{ \Illuminate\Support\Carbon::parse($claim->claimed_at)->timezone('Europe/Minsk')->format('d.m.Y H:i') }}</p>
    @empty
        <p>Действий «Взять в работу» пока нет.</p>
    @endforelse
</div>
