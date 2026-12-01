<?php

namespace App\Http\Controllers\Api;

use App\Models\Tutorial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TutorialController
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['integer', 'between:1,10000000']]);
        $page = Tutorial::where('is_published', true)->orderBy('sort_order')->orderBy('id')->paginate(10);

        return response()->json(['data' => $page->getCollection()->map->listing(),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()])->header('Cache-Control', 'no-store');
    }

    public function show(int $id): JsonResponse
    {
        $tutorial = Tutorial::where('is_published', true)->findOrFail($id);

        return response()->json(['data' => $tutorial->listing()])->header('Cache-Control', 'no-store');
    }

    public function video(string $file): BinaryFileResponse
    {
        abort_unless(Tutorial::where('is_published', true)->where('video_file', $file)->exists(), 404);
        $path = Storage::disk('local')->path('tutorials/'.$file);
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'video/mp4', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
