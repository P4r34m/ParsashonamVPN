<?php

namespace App\Http\Controllers\Admin;

use App\Models\TutorialCategory;
use App\Services\Admin\TutorialCategories;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class TutorialCategoryController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['integer', 'between:1,10000000'],
            'q' => ['nullable', 'string', 'max:160'],
            'parent_id' => ['integer', 'min:0'],
            'sort_by' => [Rule::in(['id', 'title', 'sort_order', 'created_at', 'updated_at'])],
            'direction' => [Rule::in(['asc', 'desc'])],
        ]);
        $query = TutorialCategory::query();
        if (isset($data['parent_id'])) {
            $query->where('parent_id', $data['parent_id'] ?: null);
        }
        if (filled($data['q'] ?? null)) {
            $query->where('title', 'like', '%'.$data['q'].'%');
        }
        $page = $query->orderBy($data['sort_by'] ?? 'sort_order', $data['direction'] ?? 'asc')->orderBy('id')->paginate(10);

        return response()->json(['data' => $page->getCollection()->map->listing(),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => TutorialCategory::findOrFail($id)->listing()]);
    }

    public function save(Request $request, ?int $id = null): JsonResponse
    {
        return response()->json(['data' => TutorialCategories::save($request->all(), $id)->listing()], $id ? 200 : 201);
    }

    public function destroy(int $id): Response
    {
        if (! TutorialCategories::delete($id)) {
            throw ValidationException::withMessages(['category' => 'ابتدا آموزش‌ها و زیردسته‌های این دسته را منتقل یا حذف کنید.']);
        }

        return response()->noContent();
    }
}
