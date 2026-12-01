<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Tutorial extends Model
{
    protected $fillable = ['title', 'sort_order', 'is_published', 'category_id'];

    protected $attributes = ['sort_order' => 0, 'is_published' => true];

    protected $casts = ['category_id' => 'integer', 'is_published' => 'boolean', 'sort_order' => 'integer'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(TutorialCategory::class);
    }

    public static function fileUrl(string $file): string
    {
        return rtrim(config('app.url'), '/').route('tutorial.video', ['file' => $file], false);
    }

    public function videoUrl(): string
    {
        return $this->external_url ?? self::fileUrl($this->video_file);
    }

    public function listing(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'video_url' => $this->videoUrl()];
    }

    public function adminListing(): array
    {
        return $this->listing() + $this->only(['sort_order', 'is_published', 'category_id']);
    }
}
