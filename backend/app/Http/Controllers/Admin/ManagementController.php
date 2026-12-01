<?php

namespace App\Http\Controllers\Admin;

use App\Models\AppSetting;
use App\Models\Server;
use App\Services\Admin\ServersResource;
use App\Services\Admin\TutorialsResource;
use App\Services\Admin\TutorialCategories;
use App\Services\Admin\SettingsResource;
use App\Services\Telegram\TelegramSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ManagementController
{
    public function schema(): JsonResponse
    {
        $bulk = ['key' => 'bulk-delete', 'label' => 'حذف گروهی', 'scope' => 'collection'];

        return response()->json(['resources' => [
            'tutorial-categories' => ['label' => 'دسته‌های آموزش', 'fields' => TutorialCategories::fields(), 'actions' => []],
            'tutorials' => ['label' => 'آموزش‌ها', 'fields' => TutorialsResource::fields(), 'actions' => []],
            'servers' => [
                'label' => 'سرورها', 'fields' => ServersResource::fields(),
                'actions' => [
                    $bulk,
                    ['key' => 'rotate', 'label' => 'چرخش کانفیگ‌ها', 'scope' => 'collection'],
                    ['key' => 'reorder', 'label' => 'مرتب‌سازی سرورها', 'scope' => 'collection'],
                ],
            ],
            'settings' => [
                'label' => 'تنظیمات اپ', 'fields' => SettingsResource::fields(),
                'actions' => [
                    $bulk,
                    ['key' => 'groups', 'label' => 'فهرست گروه‌های پنل', 'scope' => 'record'],
                    ['key' => 'test-panel', 'label' => 'تست اتصال پنل', 'scope' => 'record'],
                    ['key' => 'test-telegram', 'label' => 'ارسال پیام آزمایشی', 'scope' => 'record'],
                ],
            ],
        ]]);
    }

    public function index(Request $request, string $resource): JsonResponse
    {
        $servers = $resource === 'servers';
        $allowedSorts = $servers ? ['sort_order', 'updated_at'] : ['config_rotation_id', 'created_at', 'updated_at'];
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'page' => ['integer', 'min:1'],
            'sort_by' => [Rule::in($allowedSorts)],
            'direction' => [Rule::in(['asc', 'desc'])],
            'is_active' => ['boolean'],
            'is_premium' => ['boolean'],
        ]);
        $query = $this->query($resource);
        if (filled($filters['q'] ?? null)) {
            $columns = $servers ? ['name', 'country_code'] : ['min_version', 'latest_version', 'update_url',
                'admob_banner_id', 'admob_interstitial_id', 'admob_rewarded_id', 'maintenance_message'];
            $query->where(function (Builder $query) use ($columns, $filters) {
                foreach ($columns as $column) {
                    $query->orWhere($column, 'like', '%'.$filters['q'].'%');
                }
            });
        }
        if ($servers) {
            foreach (['is_active', 'is_premium'] as $field) {
                if (isset($filters[$field])) {
                    $query->where($field, $filters[$field]);
                }
            }
        }
        $query->orderBy($filters['sort_by'] ?? ($servers ? 'sort_order' : 'id'), $filters['direction'] ?? 'asc');
        $page = $query->orderBy('id')->paginate(10, $servers ? ['id', 'name'] : ['id', 'latest_version']);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($row) => [
                'id' => $row->id,
                'title' => $servers ? $row->name : "تنظیمات #{$row->id} · {$row->latest_version}",
            ]),
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function show(string $resource, int $id): JsonResponse
    {
        return response()->json(['data' => $this->values($this->query($resource)->findOrFail($id))]);
    }

    public function save(Request $request, string $resource, ?int $id = null): JsonResponse
    {
        $data = DB::transaction(function () use ($resource, $id, $request) {
            $query = $this->query($resource);
            $record = $id === null ? $query->newModelInstance() : $query->lockForUpdate()->findOrFail($id);
            $attributes = $record instanceof Server
                ? ServersResource::attributes($request, $id === null ? null : $record)
                : SettingsResource::attributes($request, $id === null, $record);
            $record->fill($attributes)->save();

            return $this->values($record->refresh());
        });
        if ($resource === 'settings') {
            TelegramSettings::flush();
        }

        return response()->json(['data' => $data], $id === null ? 201 : 200);
    }

    public function destroy(string $resource, int $id): Response
    {
        $this->query($resource)->findOrFail($id)->delete();
        if ($resource === 'settings') {
            TelegramSettings::flush();
        }

        return response()->noContent();
    }

    public function bulkDelete(Request $request, string $resource): JsonResponse
    {
        $ids = $this->ids($request);
        DB::transaction(function () use ($resource, $ids) {
            $query = $this->query($resource)->whereKey($ids);
            if ($query->lockForUpdate()->pluck('id')->count() !== count($ids)) {
                throw ValidationException::withMessages(['ids' => 'A selected record no longer exists.']);
            }
            $query->delete();
        });
        if ($resource === 'settings') {
            TelegramSettings::flush();
        }

        return response()->json(['message' => 'موارد انتخاب‌شده حذف شدند.']);
    }

    public function reorder(Request $request): JsonResponse
    {
        $ids = $this->ids($request);
        DB::transaction(function () use ($ids) {
            $rows = Server::orderBy('id')->lockForUpdate()->pluck('id')->all();
            if (count($rows) !== count($ids) || array_diff($rows, $ids)) {
                throw ValidationException::withMessages(['ids' => 'Include every current server exactly once.']);
            }
            foreach ($ids as $index => $id) {
                Server::whereKey($id)->update(['sort_order' => $index + 1]);
            }
        });

        return response()->json(['message' => 'ترتیب سرورها ذخیره شد.']);
    }

    public function rotate(): JsonResponse
    {
        $settings = AppSetting::current();
        $settings->increment('config_rotation_id');

        return response()->json(['message' => 'چرخش کانفیگ انجام شد.', 'config_rotation_id' => $settings->refresh()->config_rotation_id]);
    }

    private function query(string $resource): Builder
    {
        return $resource === 'settings' ? AppSetting::query() : Server::query();
    }

    private function values(Server|AppSetting $record): array
    {
        return $record instanceof Server ? ServersResource::values($record) : SettingsResource::values($record);
    }

    private function ids(Request $request): array
    {
        return $request->validate([
            'ids' => ['required', 'array', 'list', 'min:1'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ])['ids'];
    }
}
