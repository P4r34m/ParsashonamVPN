<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TutorialCategory extends Model
{
    protected $fillable = ['title', 'parent_id', 'sort_order'];

    protected $attributes = ['sort_order' => 0];

    protected $casts = ['parent_id' => 'integer', 'sort_order' => 'integer'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function listing(): array
    {
        return $this->only(['id', 'title', 'parent_id', 'sort_order']);
    }

    /** Show full paths so identically named folders in different branches remain distinguishable. */
    public static function choices(?int $excludeBranch = null): array
    {
        $children = self::orderBy('sort_order')->orderBy('id')->get(['id', 'parent_id', 'title'])->groupBy('parent_id');
        $options = [];
        $visit = function ($parent, string $prefix) use (&$visit, &$options, $children, $excludeBranch) {
            foreach ($children->get($parent, []) as $category) {
                if ($category->id === $excludeBranch) {
                    continue;
                }
                $label = $prefix.$category->title;
                $options[$category->id] = $label;
                $visit($category->id, $label.' / ');
            }
        };
        $visit('', '');

        return $options;
    }
}
