<?php

namespace App\Services\Admin;

use App\Models\Tutorial;
use App\Models\TutorialCategory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TutorialsResource
{
    public const MAX_VIDEO_KIB = 20480;

    public static function fields(): array
    {
        return array_map(fn ($field) => $field + ['group' => 'آموزش'], [
            ['key' => 'title', 'label' => 'عنوان آموزش', 'type' => 'text', 'required' => true],
            ['key' => 'video_url', 'label' => 'ویدیوی MP4 یا لینک مستقیم HTTPS', 'type' => 'text', 'required' => true],
            ['key' => 'category_id', 'label' => 'دستهٔ آموزش', 'type' => 'integer'],
            ['key' => 'sort_order', 'label' => 'ترتیب نمایش', 'type' => 'integer'],
            ['key' => 'is_published', 'label' => 'منتشر شده', 'type' => 'boolean'],
        ]);
    }

    public static function save(array $input, ?int $id = null): Tutorial
    {
        $data = Validator::make($input, [
            'title' => [$id ? 'sometimes' : 'present', 'required', 'string', 'max:160'],
            'video_url' => ['nullable', 'url:https', 'max:2048'],
            'video' => ['nullable', 'file', 'max:'.self::MAX_VIDEO_KIB, 'mimetypes:video/mp4'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'sort_order' => ['sometimes', 'integer', 'between:0,2147483647'],
            'is_published' => ['sometimes', 'boolean'],
        ])->validate();

        $url = $data['video_url'] ?? null;
        $video = $data['video'] ?? null;
        if ($url && parse_url($url, PHP_URL_USER) !== null) {
            throw ValidationException::withMessages(['video_url' => 'لینک ویدیو نباید شامل اطلاعات ورود باشد.']);
        }
        if ($url && $video) {
            throw ValidationException::withMessages(['video_url' => 'فقط یک منبع برای ویدیو انتخاب کنید.']);
        }

        $disk = Storage::disk('local');
        $newFile = null;
        try {
            if ($video) {
                // Unique per replacement. A stale stream URL cannot start serving new bytes mid-playback.
                $newFile = Str::uuid().'.mp4';
                abort_unless($disk->putFileAs('tutorials', $video, $newFile), 500);
            }

            return DB::transaction(function () use ($id, $data, $newFile, $url) {
                if (isset($data['category_id']) && ! TutorialCategory::query()->lockForUpdate()->find($data['category_id'])) {
                    throw ValidationException::withMessages(['category_id' => 'دستهٔ انتخاب‌شده وجود ندارد.']);
                }
                $tutorial = $id ? Tutorial::query()->lockForUpdate()->findOrFail($id) : new Tutorial;
                $oldFile = $tutorial->video_file;
                if ($newFile) {
                    $tutorial->external_url = null;
                    $tutorial->video_file = $newFile;
                } elseif ($url && (! $oldFile || $url !== $tutorial->videoUrl())) {
                    $tutorial->external_url = $url;
                    $tutorial->video_file = null;
                }
                if (! $tutorial->video_file && ! $tutorial->external_url) {
                    throw ValidationException::withMessages(['video_url' => 'یک ویدیوی MP4 بارگذاری کنید یا لینک مستقیم آن را وارد کنید.']);
                }
                $tutorial->fill(Arr::only($data, ['title', 'sort_order', 'is_published', 'category_id']))->save();
                if ($oldFile && $oldFile !== $tutorial->video_file) {
                    DB::afterCommit(fn () => rescue(fn () => Storage::disk('local')->delete('tutorials/'.$oldFile)));
                }

                return $tutorial;
            }, 3);
        } catch (\Throwable $e) {
            if ($newFile) {
                $disk->delete('tutorials/'.$newFile);
            }
            throw $e;
        }
    }

    public static function delete(int $id): void
    {
        DB::transaction(function () use ($id) {
            $tutorial = Tutorial::query()->lockForUpdate()->findOrFail($id);
            $file = $tutorial->video_file;
            $tutorial->delete();
            if ($file) {
                DB::afterCommit(fn () => rescue(fn () => Storage::disk('local')->delete('tutorials/'.$file)));
            }
        });
    }
}
