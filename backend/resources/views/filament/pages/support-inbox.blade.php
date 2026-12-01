<x-filament-panels::page>
    <div dir="rtl" class="support-inbox {{ $selected ? 'support-thread-open' : '' }}" wire:poll.visible.8s>
        <aside class="support-list" aria-label="گفت‌وگوهای اخیر">
            <h2 class="support-heading">گفت‌وگوهای اخیر</h2>
            @forelse ($threads as $thread)
                @php($last = $thread->messages->first())
                <button type="button" class="support-contact" wire:key="contact-{{ $thread->id }}"
                    aria-pressed="{{ $thread->id === $conversationId ? 'true' : 'false' }}"
                    wire:click="openConversation({{ $thread->id }})">
                    <strong>{{ $thread->alias() }}</strong>
                    <time datetime="{{ $last->created_at->toAtomString() }}">{{ $last->created_at->tz('Asia/Tehran')->format('m/d H:i') }}</time>
                    <span dir="auto">{{ $last->role === 'support' ? 'پشتیبانی · ' : '' }}{{ match ($last->kind) {
                        'diagnostic_request' => 'درخواست لاگ اتصال', 'diagnostic_report' => 'گزارش لاگ اتصال',
                        'diagnostic_declined' => 'درخواست لاگ رد شد', default => Str::limit($last->text, 70),
                    } }}</span>
                </button>
            @empty
                <p class="support-empty">هنوز گزارشی دریافت نشده است.</p>
            @endforelse
            @if ($threads->hasPages())
                <nav aria-label="صفحه‌های گفت‌وگو" class="support-controls">
                    @unless ($threads->onFirstPage())
                        <x-filament::button size="sm" color="gray" wire:click="previousPage('threads')">صفحهٔ قبل</x-filament::button>
                    @endunless
                    @if ($threads->hasMorePages())
                        <x-filament::button size="sm" color="gray" wire:click="nextPage('threads')">صفحهٔ بعد</x-filament::button>
                    @endif
                </nav>
            @endif
        </aside>

        @if ($selected)
            <section class="support-chat" wire:key="chat-{{ $selected->id }}" aria-label="تاریخچهٔ گفت‌وگو">
                <header class="support-header">
                    <h2 class="support-heading">{{ $selected->alias() }}</h2>
                    <button class="support-back" type="button" wire:click="closeConversation">بازگشت به گفت‌وگوها</button>
                </header>
                <details wire:ignore.self class="support-sub-card" wire:key="subscription-{{ $selected->public_id }}">
                    <summary>اشتراک این کاربر</summary>
                    @include('filament.pages.support-subscription-details', ['snapshot' => $subscription])
                </details>
                @if ($history['has_more'] || $beforeId)
                    <div class="support-controls">
                        @if ($history['has_more'])
                            <x-filament::button size="sm" color="gray" wire:click="older({{ collect($history['messages'])->first()['id'] }})">پیام‌های قدیمی‌تر</x-filament::button>
                        @endif
                        @if ($beforeId)
                            <x-filament::button size="sm" color="gray" wire:click="latest">تازه‌ترین پیام‌ها</x-filament::button>
                        @endif
                    </div>
                @endif
                <div class="support-history" wire:key="history-{{ $selected->id }}-{{ $beforeId ?? 'latest' }}">
                    <ol>
                        @foreach ($history['messages'] as $message)
                            <li wire:key="message-{{ $message['id'] }}" class="support-message {{ $message['role'] === 'support' ? 'support-outgoing' : '' }}">
                                <strong>{{ $message['role'] === 'support' ? 'پشتیبانی' : $selected->alias() }}</strong>
                                @switch($message['kind'] ?? 'text')
                                    @case('diagnostic_request')
                                        <p>درخواست لاگ اتصال · {{ collect($message['levels'])->map(fn ($level) => $levelLabels[$level])->join('، ') }}</p>
                                        <p>{{ match ($message['status']) {
                                            'approved' => 'کاربر ارسال لاگ را تأیید کرد.',
                                            'declined' => 'کاربر درخواست را رد کرد.',
                                            default => 'در انتظار پاسخ کاربر',
                                        } }}</p>
                                        @break
                                    @case('diagnostic_report')
                                        <details wire:ignore.self class="support-report">
                                            <summary>مشاهدهٔ گزارش لاگ اتصال</summary>
                                            <pre dir="auto">{{ $message['text'] }}</pre>
                                        </details>
                                        @break
                                    @case('diagnostic_declined')
                                        <p>کاربر درخواست ارسال لاگ اتصال را رد کرد.</p>
                                        @break
                                    @default
                                        <p dir="auto">{{ $message['text'] }}</p>
                                @endswitch
                                <time datetime="{{ $message['created_at'] }}">{{ \Carbon\CarbonImmutable::parse($message['created_at'])->tz('Asia/Tehran')->format('Y/m/d H:i') }}</time>
                            </li>
                        @endforeach
                    </ol>
                </div>
                <details wire:ignore.self class="support-diagnostic-form" wire:key="diagnostics-{{ $selected->public_id }}">
                    <summary>درخواست لاگ اتصال</summary>
                    <form wire:submit="requestDiagnostics({{ $selected->id }}, '{{ $diagnosticKey }}')">
                        <fieldset>
                            <legend>کدام لاگ‌های ۲۴ ساعت گذشته را از کاربر می‌خواهید؟</legend>
                            @foreach ($levelLabels as $value => $label)
                                <label><input type="checkbox" wire:model="diagnosticLevels" value="{{ $value }}"> {{ $label }}</label>
                            @endforeach
                        </fieldset>
                        @if ($errors->has('diagnosticLevels') || $errors->has('diagnosticLevels.*'))
                            <p role="alert">{{ $errors->first('diagnosticLevels') ?: $errors->first('diagnosticLevels.*') }}</p>
                        @endif
                        <x-filament::button size="sm" color="gray" type="submit" wire:loading.attr="disabled" wire:target="requestDiagnostics">ارسال درخواست به کاربر</x-filament::button>
                        @if (session('diagnostics-requested-for') === $selected->id)
                            <p role="status">درخواست برای کاربر ارسال شد.</p>
                        @endif
                    </form>
                </details>
                <form wire:submit="sendReply({{ $selected->id }}, '{{ $replyKey }}')" class="support-composer">
                    <label for="support-reply">پاسخ به {{ $selected->alias() }}</label>
                    <textarea dir="auto" id="support-reply" wire:model="reply" rows="2" maxlength="3000" required placeholder="پاسخ خود را بنویسید…"></textarea>
                    @error('reply') <p role="alert">{{ $message }}</p> @enderror
                    <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="sendReply">ارسال پاسخ</x-filament::button>
                </form>
            </section>
        @else
            <section class="support-placeholder"><p>برای دیدن پیام‌ها و نوشتن پاسخ، یک گفت‌وگو را انتخاب کنید.</p></section>
        @endif
    </div>

    <style>
        .support-inbox { --line: #dedee2; --muted: #585866; --surface: #fff; --soft: #f5f5f6; --accent: #ffedc5; display: grid; grid-template-columns: minmax(13rem, 0.8fr) minmax(0, 2fr); border: 1px solid var(--line); background: var(--surface); border-radius: .8rem; overflow: hidden; }
        .dark .support-inbox { --line: #38383e; --muted: #b6b6bf; --surface: #18181b; --soft: #252529; --accent: #4b371c; }
        .support-list { border-inline-end: 1px solid var(--line); }
        .support-heading { padding: .9rem 1rem; font-size: 1rem; font-weight: 650; }
        .support-contact { width: 100%; text-align: start; padding: .75rem 1rem; display: grid; grid-template-columns: 1fr auto; gap: .25rem .4rem; border-block-start: 1px solid var(--line); cursor: pointer; }
        .support-contact:hover { background: var(--soft); }
        .support-contact[aria-pressed="true"], .support-outgoing { background: var(--accent); }
        .support-contact span { grid-column: 1 / -1; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
        .support-contact span, .support-contact time, .support-message time, .support-empty, .support-placeholder { color: var(--muted); font-size: .85rem; }
        .support-controls, .support-empty, .support-placeholder { padding: .75rem 1rem; }
        .support-controls { display: flex; flex-wrap: wrap; gap: .5rem; }
        .support-placeholder { display: grid; place-items: center; min-height: 15rem; }
        .support-chat { display: flex; flex-direction: column; min-width: 0; }
        .support-header { display: flex; justify-content: space-between; align-items: center; border-block-end: 1px solid var(--line); }
        .support-back { display: none; }
        .support-sub-card { padding: .6rem 1rem; border-block-end: 1px solid var(--line); }
        .support-sub-card summary { cursor: pointer; font-weight: 600; }
        .support-history { display: flex; flex-direction: column-reverse; flex: auto; overflow: auto; height: clamp(14rem, 45vh, 32rem); }
        .support-history ol { margin: 0; padding: 1rem; display: flex; flex-direction: column; gap: .7rem; }
        .support-message { align-self: flex-start; background: var(--soft); border-radius: .8rem; max-width: 88%; padding: .55rem .8rem; overflow-wrap: anywhere; }
        .support-message.support-outgoing { align-self: flex-end; background: var(--accent); }
        .support-message strong { font-size: .78rem; }
        .support-message p { white-space: pre-wrap; margin-block: .2rem; }
        .support-contact time, .support-message time { direction: ltr; display: inline-block; font-variant-numeric: tabular-nums; }
        .support-diagnostic-form { padding: .6rem 1rem; border-block-start: 1px solid var(--line); }
        .support-diagnostic-form summary, .support-report summary { cursor: pointer; }
        .support-diagnostic-form form { padding-block-start: .65rem; }
        .support-diagnostic-form label { display: inline-flex; gap: .35rem; align-items: center; margin: .4rem 0 .65rem .8rem; }
        .support-report pre { direction: ltr; text-align: start; white-space: pre-wrap; overflow-wrap: anywhere; max-height: 16rem; overflow: auto; margin-block: .4rem; }
        .support-composer { display: grid; gap: .5rem; padding: 1rem; border-block-start: 1px solid var(--line); }
        .support-composer textarea { background: var(--surface); border: 1px solid var(--line); border-radius: .5rem; color: inherit; padding: .5rem .7rem; min-width: 0; resize: vertical; }
        .support-composer button { justify-self: end; }
        @media (max-width: 760px) {
            .support-inbox { grid-template-columns: minmax(0, 1fr); }
            .support-placeholder, .support-thread-open .support-list { display: none; }
            .support-list { border-inline-end: 0; }
            .support-back { display: inline; cursor: pointer; text-decoration: underline; padding-inline: .8rem; font-size: .83rem; }
        }
    </style>
</x-filament-panels::page>
