<?php

namespace App\Http\Controllers\Api;

use App\Services\AppUsage;
use App\Services\Security\DeviceRequestGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class UsageController
{
    public function __invoke(Request $request, DeviceRequestGuard $guard): JsonResponse
    {
        abort_if(strlen($request->getContent()) > 16384, 413);
        [$body, $device] = $guard->verify($request, '/api/v1/usage', 'usage', 15, 1600, requireSignature: true);

        $slot = intdiv(now()->timestamp, 1800) * 1800;
        $data = Validator::make($body, [
            'app_version' => ['required', 'string', 'regex:'.AppUsage::VERSION_PATTERN],
            'buckets' => ['present', 'array', 'list', 'max:48'],
            'buckets.*' => ['required', 'array:start,opens,foreground_seconds'],
            'buckets.*.start' => ['required', 'integer', 'min:0', 'max:'.$slot, 'multiple_of:1800', 'distinct'],
            'buckets.*.opens' => ['required', 'integer', 'between:0,1800'],
            'buckets.*.foreground_seconds' => ['required', 'integer', 'between:0,1800'],
        ])->validate();
        AppUsage::report($device, $data['app_version'], (int) $body['ts'], $data['buckets']);

        return response()->json(['ok' => true]);
    }
}
