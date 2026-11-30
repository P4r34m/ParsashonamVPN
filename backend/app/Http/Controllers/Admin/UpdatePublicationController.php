<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class UpdatePublicationController
{
    public function publish(): JsonResponse
    {
        // Duplicate clicks join the existing request, including while it is running.
        DB::table('app_update_publication')->where('id', 1)->whereNotIn('status', ['queued', 'running'])
            ->update(['status' => 'queued', 'version' => null, 'message' => 'درخواست ثبت شد. سرور آخرین نسخه را پیدا و منتشر می‌کند.']);
        return $this->status();
    }

    public function status(): JsonResponse
    {
        return response()->json(DB::table('app_update_publication')->where('id', 1)
            ->firstOrFail(['status', 'version', 'message']));
    }
}
