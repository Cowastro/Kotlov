@if (app(\App\Services\AfterHoursOnline::class)->active())
    <p class="text-caption-01 cl-text-2 text-center mt-8 mb-0" data-consultation-hours-note>Менеджер ответит в рабочее время</p>
@endif
