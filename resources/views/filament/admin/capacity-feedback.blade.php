<div x-data="{ busy: false }" x-on:kotlov-capacity-busy.window="busy = true"
    x-show="busy" x-cloak role="alert" aria-live="assertive"
    class="fixed bottom-4 right-4 z-[100] max-w-md rounded-xl border border-amber-400 bg-white p-4 text-gray-950 shadow-xl dark:bg-gray-900 dark:text-white"
    style="max-width: min(28rem, calc(100vw - 2rem))">
    <div class="font-semibold">Запрос не выполнен: сервер занят</div>
    <p class="mt-1 text-sm">Подождите несколько секунд и повторите действие. Не обновляйте страницу: введённые данные остаются в форме.</p>
    <button type="button" x-on:click="busy = false" class="mt-3 text-sm font-semibold underline">Понятно</button>
</div>
<script>
{!! file_get_contents(resource_path('js/admin-capacity-feedback.js')) !!}
</script>
