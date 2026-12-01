<?php

namespace App\Models;

use App\Exceptions\ApiException;
use App\Services\Support\DiagnosticReport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SupportConversation extends Model
{
    public const DIAGNOSTIC_LEVEL_LABELS = ['info' => 'اطلاعات', 'warning' => 'هشدار', 'error' => 'خطا'];

    public $timestamps = false;

    protected $fillable = ['device_id', 'public_id'];

    public static function forDevice(Device $device): self
    {
        // Device IDs survive app updates and key renewal. A new signing identity
        // gets a fresh chat, even if it supplies an old Android/install identifier.
        return static::firstOrCreate(['device_id' => $device->id], ['public_id' => (string) Str::uuid()]);
    }

    public function alias(): string
    {
        return 'یار '.$this->id;
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'conversation_id');
    }

    public function history(array $input): array
    {
        $cursor = Validator::make($input, [
            'before_id' => ['sometimes', 'integer', 'min:1', 'prohibits:after_id'],
            'after_id' => ['sometimes', 'integer', 'min:0', 'prohibits:before_id'],
            'limit' => ['sometimes', 'integer', 'between:1,50'],
        ])->validate();

        $query = $this->messages();
        if (isset($cursor['after_id'])) {
            $query->where('id', '>', $cursor['after_id'])->orderBy('id');
        } else {
            if (isset($cursor['before_id'])) {
                $query->where('id', '<', $cursor['before_id']);
            }
            $query->orderByDesc('id');
        }

        $pageSize = (int) ($cursor['limit'] ?? 50);
        $messages = $query->limit($pageSize + 1)->get();

        return [
            'alias' => $this->alias(),
            'messages' => $messages->take($pageSize)->sortBy('id')->values()->map->forChat(),
            'has_more' => $messages->count() > $pageSize,
        ];
    }

    public function addMessage(string $role, array $input): array
    {
        $data = Validator::make($input, [
            'client_id' => ['required', 'uuid'],
            'kind' => ['missing'], 'request_id' => ['missing'], 'levels' => ['missing'],
            'status' => ['missing'], 'approved' => ['missing'], 'report' => ['missing'],
            'text' => ['required', 'string', 'max:3000', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F]/u'],
        ])->validate();

        $text = trim($data['text']);
        // A poll cursor must not skip an earlier auto-increment ID whose
        // transaction commits after a later message in this conversation.
        $message = DB::transaction(function () use ($role, $data, $text) {
            self::query()->lockForUpdate()->findOrFail($this->id);

            return $this->messages()->firstOrCreate([
                'role' => $role, 'client_id' => strtolower($data['client_id']),
            ], ['text' => $text, 'created_at' => now()]);
        }, 5);
        if ($message->request_id !== null || $message->text !== $text) {
            throw new ApiException('bad_request', 'Message ID already used for a different text.', statusOverride: 409);
        }

        return ['alias' => $this->alias(), 'message' => $message->forChat()];
    }

    public function requestDiagnostics(array $input): array
    {
        $data = Validator::make($input, [
            'client_id' => ['required', 'uuid'],
            'levels' => ['required', 'array', 'list', 'between:1,3'],
            'levels.*' => ['required', 'string', 'distinct:strict', Rule::in(array_keys(self::DIAGNOSTIC_LEVEL_LABELS))],
        ])->validate();
        $requestId = strtolower($data['client_id']);
        $selected = array_intersect_key(self::DIAGNOSTIC_LEVEL_LABELS, array_flip($data['levels']));
        $levels = array_keys($selected);
        $text = 'پشتیبانی درخواست بررسی لاگ‌های ۲۴ ساعت اخیر برنامه را دارد ('.implode('، ', $selected).'). '
            .'برای مشاهده و تأیید یا رد درخواست، آن را در نسخه به‌روز برنامه باز کنید.';

        $message = DB::transaction(function () use ($requestId, $levels, $text) {
            self::query()->lockForUpdate()->findOrFail($this->id);
            $prompt = $this->messages()->firstOrCreate(['role' => 'support', 'client_id' => $requestId], [
                'kind' => 'diagnostic_request', 'request_id' => $requestId, 'levels' => $levels,
                'diagnostic_status' => 'pending', 'text' => $text, 'created_at' => now(),
            ]);
            if ($prompt->kind !== 'diagnostic_request' || $prompt->levels !== $levels) {
                throw new ApiException('bad_request', 'Request ID already in use.', statusOverride: 409);
            }

            return $prompt;
        }, 5);

        return ['alias' => $this->alias(), 'message' => $message->forChat()];
    }

    public function respondToDiagnostics(array $input, ?int $sentAt = null): array
    {
        $approved = ($input['approved'] ?? null) === true;
        $data = Validator::make($input, [
            'request_id' => ['required', 'uuid'],
            'approved' => ['required', 'boolean:strict'],
            'report' => $approved ? ['required', 'string', 'max:2800'] : ['missing'],
            'levels' => ['missing'], 'kind' => ['missing'], 'status' => ['missing'],
        ])->validate();
        $requestId = strtolower($data['request_id']);
        $text = $approved ? "گزارش عیب‌یابی تأییدشده\n".$data['report'] : 'کاربر درخواست ارسال لاگ‌های برنامه را رد کرد.';
        $status = $approved ? 'approved' : 'declined';

        $message = DB::transaction(function () use ($requestId, $status, $text, $approved, $data, $sentAt) {
            self::query()->lockForUpdate()->findOrFail($this->id);
            $prompt = $this->messages()->where('request_id', $requestId)->where('kind', 'diagnostic_request')->firstOrFail();
            $existing = $this->messages()->where('role', 'user')->where('request_id', $requestId)->first();
            if ($existing) {
                if ($existing->diagnostic_status !== $status || $existing->text !== $text) {
                    throw new ApiException('bad_request', 'This diagnostic request has already been answered.', statusOverride: 409);
                }

                return $existing;
            }
            if ($approved) {
                DiagnosticReport::validate($data['report'], $prompt->levels, $sentAt ?? now()->getTimestamp());
            }

            $reply = $this->messages()->create([
                'role' => 'user', 'client_id' => (string) Str::uuid(), 'request_id' => $requestId,
                'kind' => $approved ? 'diagnostic_report' : 'diagnostic_declined', 'levels' => $prompt->levels,
                'diagnostic_status' => $status, 'text' => $text, 'created_at' => now(),
            ]);
            $prompt->update(['diagnostic_status' => $status]);

            return $reply;
        }, 5);

        return ['alias' => $this->alias(), 'message' => $message->forChat()];
    }
}
