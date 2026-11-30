<?php

namespace App\Http\Controllers\Admin;

use App\Services\Telegram\FreeAppRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationsController
{
    public function poll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'chat_id' => ['required', 'string', 'regex:/^-[1-9][0-9]{0,18}$/D'],
            'thread_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => FreeAppRelay::poll($data['chat_id'], (int) $data['thread_id'])]);
    }

    public function ack(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'list', 'min:1', 'max:'.FreeAppRelay::BATCH],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        FreeAppRelay::acknowledge($data['ids']);

        return response()->json(['ok' => true]);
    }
}
