<?php

namespace App\Http\Controllers\Admin;

use App\Models\SupportConversation;
use App\Models\SupportMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportRelayController
{
    public function conversations(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000000']]);
        $page = SupportConversation::query()->has('messages')
            ->withMax('messages', 'id')->orderByDesc('messages_max_id')->paginate(12);

        return response()->json([
            'data' => $page->getCollection()->map(fn (SupportConversation $conversation) => [
                'conversation_id' => $conversation->public_id, 'alias' => $conversation->alias(),
            ]),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function pending(): JsonResponse
    {
        $messages = SupportMessage::query()
            ->join('support_conversations as c', 'c.id', '=', 'support_messages.conversation_id')
            ->where('role', 'user')->whereNull('delivered_at')
            ->orderBy('support_messages.id')->limit(20)
            ->get(['support_messages.id', 'support_messages.text', 'support_messages.kind', 'support_messages.request_id', 'support_messages.levels', 'support_messages.diagnostic_status', 'c.id as alias_id', 'c.public_id'])
            ->map(fn (SupportMessage $m) => $m->diagnosticFields() + [
                'id' => $m->id, 'text' => $m->text, 'conversation_id' => $m->public_id,
                'alias' => 'یار '.$m->alias_id,
            ]);

        return response()->json(['data' => $messages]);
    }

    public function acknowledge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        SupportMessage::query()->whereIn('id', $data['ids'])->where('role', 'user')
            ->whereNull('delivered_at')->update(['delivered_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function history(Request $request, SupportConversation $conversation): JsonResponse
    {
        return response()->json($conversation->history($request->query()));
    }

    public function reply(Request $request, SupportConversation $conversation): JsonResponse
    {
        return response()->json($conversation->addMessage('support', $request->all()));
    }

    public function requestDiagnostics(Request $request, SupportConversation $conversation): JsonResponse
    {
        return response()->json($conversation->requestDiagnostics($request->all()));
    }
}
