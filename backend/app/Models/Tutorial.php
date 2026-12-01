<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tutorial extends Model
{
    protected $fillable = ['title', 'sort_order', 'is_published'];

    protected $attributes = ['sort_order' => 0, 'is_published' => true];

    protected $casts = ['is_published' => 'boolean', 'sort_order' => 'integer'];

    public function videoUrl(): string
    {
        return $this->external_url ?? rtrim(config('app.url'), '/').route('tutorial.video', ['file' => $this->video_file], false);
    }

    public function listing(): array
    {
        return ['id' => $this->id, 'title' => $this->title, 'video_url' => $this->videoUrl()];
    }

    public function adminListing(): array
    {
        return $this->listing() + $this->only(['sort_order', 'is_published']);
    }
}
