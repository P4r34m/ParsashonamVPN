<?php

namespace App\Http\Controllers\Admin;

use App\Models\Tutorial;
use App\Services\Admin\TutorialsResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class TutorialController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['integer', 'between:1,10000000'],
            'category_id' => ['integer', 'min:0'],
            'q' => ['nullable', 'string', 'max:160'],
            'sort_by' => [Rule::in(['id', 'title', 'sort_order', 'created_at', 'updated_at'])],
            'direction' => [Rule::in(['asc', 'desc'])],
        ]);
        $page = Tutorial::query()->when(filled($data['q'] ?? null), fn ($q) => $q->where('title', 'like', '%'.$data['q'].'%'))
            ->when(isset($data['category_id']), fn ($q) => $q->where('category_id', $data['category_id'] ?: null))
            ->orderBy($data['sort_by'] ?? 'sort_order', $data['direction'] ?? 'asc')->orderBy('id')->paginate(10);

        return response()->json(['data' => $page->getCollection()->map->adminListing(),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => Tutorial::findOrFail($id)->adminListing()]);
    }

    public function save(Request $request, ?int $id = null): JsonResponse
    {
        $tutorial = TutorialsResource::save($request->all(), $id);

        return response()->json(['data' => $tutorial->adminListing()], $id ? 200 : 201);
    }

    public function destroy(int $id): Response
    {
        TutorialsResource::delete($id);

        return response()->noContent();
    }
}
