<x-filament-panels::layout.simple>
    <section dir="rtl">
        <h1 style="font-size:1.2rem;font-weight:650">اشتراک {{ $chat->alias() }}</h1>
        @include('filament.pages.support-subscription-details', ['snapshot' => $subscription])
        <x-filament::link :href="route('filament.admin.pages.support-inbox', ['conversation' => $chat->public_id])">بازگشت به گفت‌وگو</x-filament::link>
    </section>
</x-filament-panels::layout.simple>
