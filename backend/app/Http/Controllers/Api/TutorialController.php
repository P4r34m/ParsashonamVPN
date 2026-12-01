<?php

namespace App\Http\Controllers\Api;

use App\Models\Tutorial;
use App\Models\TutorialCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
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

    public function browse(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['integer', 'between:1,10000000'],
            'category_id' => ['integer', 'min:1'],
        ]);
        $category = isset($data['category_id']) ? TutorialCategory::findOrFail($data['category_id']) : null;

        $folders = TutorialCategory::where('parent_id', $category?->id)->select('id', 'title', 'sort_order')
            ->selectRaw('0 AS item_order, NULL AS external_url, NULL AS video_file');
        $lessons = Tutorial::where('category_id', $category?->id)->where('is_published', true)->select('id', 'title', 'sort_order')
            ->selectRaw('1 AS item_order, external_url, video_file');

        $page = DB::query()->fromSub($folders->unionAll($lessons), 'items')
            ->orderBy('item_order')->orderBy('sort_order')->orderBy('id')->paginate(10);
        $items = $page->getCollection()->map(function ($item) {
            $entry = ['id' => (int) $item->id, 'title' => $item->title];
            if (! $item->item_order) {
                return ['type' => 'category'] + $entry;
            }

            return ['type' => 'tutorial', 'video_url' => $item->external_url ?? Tutorial::fileUrl($item->video_file)] + $entry;
        });

        return response()->json(['category' => $category?->only(['id', 'title', 'parent_id']), 'data' => $items,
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
