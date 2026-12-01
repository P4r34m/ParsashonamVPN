<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Models\SupportConversation;
use App\Services\Security\DeviceRequestGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportController
{
    public function history(Request $request, DeviceRequestGuard $guard): JsonResponse
    {
        if (strlen($request->getContent()) > 8192) {
            throw new ApiException('payload_too_large');
        }
        [$body, $device] = $guard->verify($request, '/api/v1/support/history', 'support-history', 30, 18000, requireSignature: true);

        return response()->json(SupportConversation::forDevice($device)->history($body))->header('Cache-Control', 'no-store');
    }

    public function send(Request $request, DeviceRequestGuard $guard): JsonResponse
    {
        // A Unicode code point encoded as a JSON surrogate pair takes 12 bytes.
        if (strlen($request->getContent()) > 40000) {
            throw new ApiException('payload_too_large');
        }
        [$body, $device] = $guard->verify($request, '/api/v1/support/send', 'support-send', 12, 150, requireSignature: true);

        return response()->json(SupportConversation::forDevice($device)->addMessage('user', $body))->header('Cache-Control', 'no-store');
    }

    public function respondToDiagnostics(Request $request, DeviceRequestGuard $guard): JsonResponse
    {
        if (strlen($request->getContent()) > 40000) {
            throw new ApiException('payload_too_large');
        }
        [$body, $device] = $guard->verify($request, '/api/v1/support/diagnostics/respond', 'support-diagnostics', 12, 150, requireSignature: true);

        return response()->json(SupportConversation::forDevice($device)->respondToDiagnostics($body, intdiv((int) $body['ts'], 1000)))->header('Cache-Control', 'no-store');
    }
}
