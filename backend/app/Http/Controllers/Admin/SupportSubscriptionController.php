<?php

namespace App\Http\Controllers\Admin;

use App\Models\SupportConversation;
use App\Services\Admin\SupportSubscription;
use Illuminate\Http\Response;

final class SupportSubscriptionController
{
    public function __invoke(SupportConversation $conversation, SupportSubscription $subscriptions): Response
    {
        return response()->view('filament.pages.support-subscription', [
            'chat' => $conversation,
            'subscription' => $subscriptions->read($conversation),
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }
}
