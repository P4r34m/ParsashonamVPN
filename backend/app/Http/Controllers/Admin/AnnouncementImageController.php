<?php

namespace App\Http\Controllers\Admin;

use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnnouncementImageController
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'settings_id' => ['required', 'integer', 'min:1'],
            'target' => ['sometimes', 'required', 'in:announcement,entry_banner'],
            'image' => ['bail', 'required', 'file', 'max:5120', 'image',
                'mimetypes:image/jpeg,image/png,image/webp', 'dimensions:max_width=8192,max_height=8192'],
        ]);
        $image = $request->file('image');
        $extension = match ($image->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        };
        $name = hash_file('sha256', $image->getRealPath()).'.'.$extension;
        $disk = Storage::disk('local');
        if (AppSetting::current()->getKey() !== (int) $data['settings_id']) {
            return response()->json(['error' => 'settings_changed'], 409);
        }
        if (! $disk->exists("announcements/$name")) {
            abort_unless($disk->putFileAs('announcements', $image, $name), 500);
        }
        $url = rtrim(config('app.url'), '/').route('announcement.image', ['name' => $name], false);
        $field = ($data['target'] ?? 'announcement') === 'entry_banner' ? 'entry_banner_image_url' : 'announcement_image_url';
        return DB::transaction(function () use ($data, $url, $field) {
            $settings = AppSetting::query()->orderBy('id')->lockForUpdate()->first();
            if (! $settings || $settings->getKey() !== (int) $data['settings_id']) {
                return response()->json(['error' => 'settings_changed'], 409);
            }
            $settings->update([$field => $url]);
            return response()->json(['image_url' => $url]);
        });
    }

    public function show(string $name): StreamedResponse
    {
        $disk = Storage::disk('local');
        $path = "announcements/$name";
        abort_unless($disk->exists($path), 404);
        return $disk->response($path, null, [
            'Cache-Control' => 'public, max-age=86400, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
