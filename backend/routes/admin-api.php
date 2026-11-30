<?php

use App\Http\Controllers\Admin\AnnouncementImageController;
use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\ManagementController;
use App\Http\Controllers\Admin\NotificationsController;
use App\Http\Controllers\Admin\UpdatePublicationController;
use App\Http\Controllers\Admin\SupportRelayController;
use App\Http\Middleware\AuthenticatePanelAdmin;
use App\Services\Admin\SettingsResource;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/v1')->middleware(['throttle:180,1,admin-api', AuthenticatePanelAdmin::class])->group(function () {
    Route::post('free-app/notifications/poll', [NotificationsController::class, 'poll']);
    Route::post('free-app/notifications/ack', [NotificationsController::class, 'ack']);
    Route::post('free-app/updates/publish', [UpdatePublicationController::class, 'publish']);
    Route::get('free-app/updates/status', [UpdatePublicationController::class, 'status']);
    Route::get('support/conversations', [SupportRelayController::class, 'conversations']);
    Route::get('support/pending', [SupportRelayController::class, 'pending']);
    Route::post('support/ack', [SupportRelayController::class, 'acknowledge']);
    Route::get('support/conversations/{conversation:public_id}/history', [SupportRelayController::class, 'history'])->whereUuid('conversation');
    Route::post('support/conversations/{conversation:public_id}/reply', [SupportRelayController::class, 'reply'])->whereUuid('conversation');

    Route::post('announcement/image', [AnnouncementImageController::class, 'store']);
    Route::get('analytics/summary', [AnalyticsController::class, 'summary']);
    Route::get('analytics/installations', [AnalyticsController::class, 'installations']);
    Route::get('schema', [ManagementController::class, 'schema']);
    Route::post('servers/rotate', [ManagementController::class, 'rotate']);
    Route::post('servers/reorder', [ManagementController::class, 'reorder']);
    Route::get('settings/{model}/groups', [SettingsResource::class, 'groups'])->whereNumber('model');
    Route::post('settings/{model}/test-panel', [SettingsResource::class, 'testPanel'])->whereNumber('model');
    Route::post('settings/{model}/test-telegram', [SettingsResource::class, 'testTelegram'])->whereNumber('model');

    Route::controller(ManagementController::class)->prefix('{resource}')->where(['resource' => 'servers|settings'])->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'save');
        Route::post('bulk-delete', 'bulkDelete');
        Route::get('{id}', 'show')->whereNumber('id');
        Route::patch('{id}', 'save')->whereNumber('id');
        Route::delete('{id}', 'destroy')->whereNumber('id');
    });
});
