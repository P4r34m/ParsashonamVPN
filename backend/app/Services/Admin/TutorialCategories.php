<?php

namespace App\Services\Admin;

use App\Models\Tutorial;
use App\Models\TutorialCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TutorialCategories
{
    public static function fields(): array
    {
        return [
            ['key' => 'title', 'label' => 'نام دسته', 'type' => 'text', 'group' => 'دسته', 'required' => true],
            ['key' => 'parent_id', 'label' => 'دستهٔ بالادست', 'type' => 'integer', 'group' => 'دسته'],
            ['key' => 'sort_order', 'label' => 'ترتیب نمایش', 'type' => 'integer', 'group' => 'دسته'],
        ];
    }

    public static function save(array $input, ?int $id = null): TutorialCategory
    {
        $data = Validator::make($input, [
            'title' => [$id ? 'sometimes' : 'present', 'required', 'string', 'max:160'],
            'parent_id' => ['nullable', 'integer', 'min:1'],
            'sort_order' => ['sometimes', 'integer', 'between:0,2147483647'],
        ])->validate();

        return DB::transaction(function () use ($id, $data) {
            // Lock in one deterministic order, including both branches of a move.
            // Two concurrent moves must not independently accept A→B and B→A.
            $parents = TutorialCategory::orderBy('id')->lockForUpdate()->pluck('parent_id', 'id');
            $category = $id ? TutorialCategory::findOrFail($id) : new TutorialCategory;
            $parent = $data['parent_id'] ?? null;
            while ($parent !== null) {
                $parent = (int) $parent;
                if ($parent === $id || ! $parents->has($parent)) {
                    throw ValidationException::withMessages(['parent_id' => 'یک دستهٔ بالادست معتبر خارج از این شاخه انتخاب کنید.']);
                }
                $parent = $parents[$parent];
            }
            $category->fill($data)->save();

            return $category;
        }, 5);
    }

    public static function delete(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $category = TutorialCategory::query()->lockForUpdate()->findOrFail($id);
            if (TutorialCategory::where('parent_id', $id)->exists() || Tutorial::where('category_id', $id)->exists()) {
                return false;
            }

            return (bool) $category->delete();
        }, 5);
    }
}
