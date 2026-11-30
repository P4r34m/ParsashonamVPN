<?php

namespace App\Models;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SupportConversation extends Model
{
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
        if ($message->text !== $text) {
            throw new ApiException('bad_request', 'Message ID already used for a different text.', statusOverride: 409);
        }

        return ['alias' => $this->alias(), 'message' => $message->forChat()];
    }
}
