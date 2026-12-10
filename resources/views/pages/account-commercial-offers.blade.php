@extends('layouts.amerce')
@section('content')
<main id="wrapper" class="account-offers">
    <section class="flat-spacing"><div class="container">
        <p><a href="{{ route('account') }}" class="link">← Личный кабинет</a></p>
        <h3>Мои КП</h3>
        <p class="text-body-1 cl-text-2">Сохранённые предложения KOTLOV.BY. Состав и согласованные цены открываются в исходном КП.</p>
        <div class="account-offers-list">
        @forelse($savedOffers as $saved)
            @php($available = $saved->link?->isUsable())
            <article class="account-offer-card">
                <div><h5>{{ $saved->document->reference() }}</h5><p class="text-caption-01 cl-text-2">от {{ $saved->document->issued_at->format('d.m.Y') }} · {{ \App\Models\CommercialDocument::STATUSES[$saved->document->status] ?? 'Предложение' }}</p>
                @if($available)<strong>{{ number_format((float)$saved->document->total,2,',',' ') }} {{ $saved->document->currency }}</strong>
                @else<p>Ссылка недоступна. Попросите менеджера обновить предложение.</p>@endif</div>
                @if($available)<a class="tf-btn btn-primary" href="{{ route('account.offers.open',$saved->id) }}">Открыть КП</a>@endif
            </article>
        @empty
            <div class="account-offer-card"><p>Пока нет сохранённых КП. Откройте предложение из письма и нажмите «Сохранить КП в личном кабинете».</p></div>
        @endforelse
        </div>
    </div></section>
</main>
@endsection
@push('styles')
<style>.account-offers-list{display:grid;gap:16px;margin-top:24px}.account-offer-card{display:flex;justify-content:space-between;align-items:center;gap:20px;padding:24px;border:1px solid #e7e7e7;border-radius:14px;background:#fff;min-width:0}.account-offer-card h5{overflow-wrap:anywhere}.account-offer-card .tf-btn{flex-shrink:0}@media(max-width:575px){.account-offer-card{align-items:stretch;flex-direction:column;padding:18px}.account-offer-card .tf-btn{justify-content:center}}</style>
@endpush
