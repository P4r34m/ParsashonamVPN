<?php

namespace App\Filament\Pages;

use App\Models\SupportConversation;
use App\Services\Admin\SupportSubscription;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

class SupportInbox extends Page
{
    use WithPagination;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?string $title = 'پیام‌های پشتیبانی';

    protected string $view = 'filament.pages.support-inbox';

    #[Locked]
    public ?int $conversationId = null;

    #[Locked]
    public ?int $beforeId = null;

    #[Locked]
    public string $replyKey = '';

    #[Locked]
    public array $subscription = [];

    public string $reply = '';

    #[Locked]
    public string $diagnosticKey = '';

    public array $diagnosticLevels = ['error', 'warning'];

    public function mount(): void
    {
        $uuid = request()->query('conversation');
        if (is_string($uuid) && Str::isUuid($uuid)) {
            $this->openConversation(SupportConversation::where('public_id', $uuid)->firstOrFail()->id);
        }
    }

    public static function canAccess(): bool
    {
        return Filament::auth()->user()?->canAccessPanel(Filament::getCurrentOrDefaultPanel()) === true;
    }

    public function openConversation(int $id): void
    {
        $chat = SupportConversation::query()->has('messages')->findOrFail($id);
        $this->subscription = app(SupportSubscription::class)->read($chat);

        if ($this->conversationId === $id) {
            return;
        }

        $this->conversationId = $id;
        $this->beforeId = null;
        $this->reply = '';
        $this->replyKey = (string) Str::uuid();
        $this->diagnosticKey = (string) Str::uuid();
        $this->reset('diagnosticLevels');
        $this->resetValidation();
    }

    public function closeConversation(): void
    {
        $this->conversationId = null;
        $this->subscription = [];
        $this->reply = '';
        $this->resetValidation();
    }

    public function older(int $beforeId): void
    {
        $this->beforeId = max(1, $beforeId);
    }

    public function latest(): void
    {
        $this->beforeId = null;
    }

    public function sendReply(int $conversationId, string $replyKey): void
    {
        // A delayed submit from a previous thread or composer must never send a draft to a different user.
        if ($conversationId !== $this->conversationId || $replyKey !== $this->replyKey) {
            return;
        }

        $this->reply = trim($this->reply);
        $this->validate(['reply' => ['required', 'string', 'max:3000', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F]/u']], [
            'reply.required' => 'متن پاسخ را بنویسید.',
            'reply.max' => 'پاسخ می‌تواند تا ۳۰۰۰ نویسه باشد.',
            'reply.not_regex' => 'متن پاسخ نویسهٔ نامعتبر دارد.',
        ]);

        SupportConversation::findOrFail($conversationId)->addMessage('support', [
            'client_id' => $replyKey,
            'text' => $this->reply,
        ]);

        $this->reply = '';
        $this->replyKey = (string) Str::uuid();
        $this->latest();
    }

    public function requestDiagnostics(int $conversationId, string $key): void
    {
        if ($conversationId !== $this->conversationId || $key !== $this->diagnosticKey) {
            return;
        }

        $this->validate([
            'diagnosticLevels' => ['required', 'array', 'min:1', 'max:3', 'list'],
            'diagnosticLevels.*' => ['string', 'distinct', Rule::in(array_keys(SupportConversation::DIAGNOSTIC_LEVEL_LABELS))],
        ], [
            'diagnosticLevels.required' => 'دست‌کم یک سطح را انتخاب کنید.',
            'diagnosticLevels.*.in' => 'سطح انتخاب‌شده معتبر نیست.',
            'diagnosticLevels.*.distinct' => 'هر سطح را یک بار انتخاب کنید.',
        ]);

        SupportConversation::findOrFail($conversationId)->requestDiagnostics([
            'client_id' => $key,
            'levels' => $this->diagnosticLevels,
        ]);

        $this->diagnosticKey = (string) Str::uuid();
        session()->flash('diagnostics-requested-for', $conversationId);
        $this->latest();
    }

    protected function getViewData(): array
    {
        $threads = SupportConversation::query()->has('messages')
            ->withMax('messages', 'id')
            ->with(['messages' => fn ($query) => $query->latest('id')->limit(1)])
            ->orderByDesc('messages_max_id')
            ->simplePaginate(12, pageName: 'threads');

        $selected = $this->conversationId ? SupportConversation::find($this->conversationId) : null;

        return [
            'threads' => $threads,
            'levelLabels' => SupportConversation::DIAGNOSTIC_LEVEL_LABELS,
            'selected' => $selected,
            'history' => $selected?->history($this->beforeId ? ['before_id' => $this->beforeId] : []),
        ];
    }
}
