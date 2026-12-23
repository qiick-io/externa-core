<?php

/**
 * Admin routes for users, groups, roles, permissions, activity logs, and the file manager.
 *
 * All routes require `auth` and `verified`. Each action is gated by a Spatie `permission:*`
 * middleware alias except bulk actions that enforce authorization in the controller.
 */

use App\Enums\PermissionEnum;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\ApiKeyController;
use App\Http\Controllers\Admin\ApiKeyRotationController;
use App\Http\Controllers\Admin\FileAttachmentController;
use App\Http\Controllers\Admin\FileChunkUploadController;
use App\Http\Controllers\Admin\FileController;
use App\Http\Controllers\Admin\FileDownloadController;
use App\Http\Controllers\Admin\FileFavoriteController;
use App\Http\Controllers\Admin\FileOrganizationController;
use App\Http\Controllers\Admin\FileTagController;
use App\Http\Controllers\Admin\FileTrashController;
use App\Http\Controllers\Admin\FileUploadController;
use App\Http\Controllers\Admin\JobMonitorController;
use App\Http\Controllers\Admin\PendingToolCallController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\RoleDeletionController;
use App\Http\Controllers\Admin\RoleDuplicateController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserGroupController;
use App\Http\Controllers\Admin\UserGroupTrashController;
use App\Http\Controllers\Admin\UserTrashController;
use App\Http\Middleware\GuardAccessMutationMiddleware;
use App\Http\Middleware\RequireSensitiveConfirmationMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('users', [UserController::class, 'index'])
        ->middleware('permission:'.PermissionEnum::CanShowUsers->value)
        ->name('users.index');

    Route::post('users', [UserController::class, 'store'])
        ->middleware('permission:'.PermissionEnum::CanCreateUsers->value)
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class])
        ->name('users.store');

    Route::put('users/{user}', [UserController::class, 'update'])
        ->middleware('permission:'.PermissionEnum::CanEditUsers->value)
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class])
        ->name('users.update');

    Route::delete('users/{user}', [UserController::class, 'destroy'])
        ->middleware('permission:'.PermissionEnum::CanDeleteUsers->value)
        ->middleware(RequireSensitiveConfirmationMiddleware::class)
        ->name('users.destroy');

    Route::post('users/{user}/restore', [UserTrashController::class, 'restore'])
        ->middleware('permission:'.PermissionEnum::CanRestoreUsers->value)
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class])
        ->name('users.restore');

    Route::delete('users/{user}/force', [UserTrashController::class, 'forceDelete'])
        ->middleware('permission:'.PermissionEnum::CanForceDeleteUsers->value)
        ->middleware(RequireSensitiveConfirmationMiddleware::class)
        ->name('users.force-delete');

    Route::post('users/bulk-actions', [UserTrashController::class, 'bulkActions'])
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class])
        ->name('users.bulk-actions');

    Route::get('groups', [UserGroupController::class, 'index'])
        ->middleware('permission:'.PermissionEnum::CanShowGroups->value)
        ->name('groups.index');

    Route::post('groups', [UserGroupController::class, 'store'])
        ->middleware('permission:'.PermissionEnum::CanCreateGroups->value)
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
        ->name('groups.store');

    Route::put('groups/{group}', [UserGroupController::class, 'update'])
        ->middleware('permission:'.PermissionEnum::CanEditGroups->value)
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
        ->name('groups.update');

    Route::delete('groups/{group}', [UserGroupController::class, 'destroy'])
        ->middleware('permission:'.PermissionEnum::CanDeleteGroups->value)
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
        ->name('groups.destroy');

    Route::post('groups/{group}/restore', [UserGroupTrashController::class, 'restore'])
        ->middleware('permission:'.PermissionEnum::CanRestoreGroups->value)
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
        ->name('groups.restore');

    Route::delete('groups/{group}/force', [UserGroupTrashController::class, 'forceDelete'])
        ->middleware('permission:'.PermissionEnum::CanForceDeleteGroups->value)
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
        ->name('groups.force-delete');

    Route::post('groups/bulk-actions', [UserGroupTrashController::class, 'bulkActions'])
        ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
        ->name('groups.bulk-actions');

    /*
     * Access settings: roles, permissions, API keys live under /settings/*.
     * Legacy /roles, /permissions, /api-keys GET paths redirect below.
     */
    Route::prefix('settings')->group(function () {
        Route::get('roles', [RoleController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowRoles->value)
            ->name('roles.index');

        Route::get('roles/create', [RoleController::class, 'create'])
            ->middleware('permission:'.PermissionEnum::CanCreateRoles->value)
            ->name('roles.create');

        Route::post('roles', [RoleController::class, 'store'])
            ->middleware('permission:'.PermissionEnum::CanCreateRoles->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('roles.store');

        Route::post('roles/{role}/duplicate', [RoleDuplicateController::class, 'duplicate'])
            ->middleware('permission:'.PermissionEnum::CanCreateRoles->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('roles.duplicate');

        Route::get('roles/{role}/edit', [RoleController::class, 'edit'])
            ->middleware('permission:'.PermissionEnum::CanEditRoles->value)
            ->name('roles.edit');

        Route::put('roles/{role}', [RoleController::class, 'update'])
            ->middleware('permission:'.PermissionEnum::CanEditRoles->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('roles.update');

        Route::delete('roles/{role}', [RoleDeletionController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanDeleteRoles->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('roles.destroy');

        Route::post('roles/bulk-actions', [RoleDeletionController::class, 'bulkActions'])
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('roles.bulk-actions');

        Route::get('api-keys', [ApiKeyController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowApiKeys->value)
            ->name('api-keys.index');

        Route::post('api-keys', [ApiKeyController::class, 'store'])
            ->middleware('permission:'.PermissionEnum::CanManageApiKeys->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class])
            ->name('api-keys.store');

        Route::post('api-keys/{apiKey}/rotate', ApiKeyRotationController::class)
            ->middleware('permission:'.PermissionEnum::CanManageApiKeys->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class])
            ->name('api-keys.rotate');

        Route::delete('api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanManageApiKeys->value)
            ->middleware(RequireSensitiveConfirmationMiddleware::class)
            ->name('api-keys.destroy');

        Route::get('permissions', [PermissionController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowPermissions->value)
            ->name('permissions.index');

        Route::post('permissions', [PermissionController::class, 'store'])
            ->middleware('permission:'.PermissionEnum::CanCreatePermissions->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('permissions.store');

        Route::put('permissions/{permission}', [PermissionController::class, 'update'])
            ->middleware('permission:'.PermissionEnum::CanEditPermissions->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('permissions.update');

        Route::delete('permissions/{permission}', [PermissionController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanDeletePermissions->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('permissions.destroy');

        Route::post('permissions/sync', [PermissionController::class, 'sync'])
            ->middleware('permission:'.PermissionEnum::CanEditPermissions->value)
            ->middleware([RequireSensitiveConfirmationMiddleware::class, GuardAccessMutationMiddleware::class.':instance-admin'])
            ->name('permissions.sync');
    });

    Route::redirect('roles', '/settings/roles');
    Route::redirect('roles/create', '/settings/roles/create');
    Route::redirect('roles/{role}/edit', '/settings/roles/{role}/edit');
    Route::redirect('api-keys', '/settings/api-keys');
    Route::redirect('permissions', '/settings/permissions');

    Route::get('activity-logs', [ActivityLogController::class, 'index'])
        ->middleware('permission:'.PermissionEnum::CanShowActivityLogs->value)
        ->name('activity-logs.index');
    Route::get('activity-logs/export', [ActivityLogController::class, 'export'])
        ->middleware('permission:'.PermissionEnum::CanShowActivityLogs->value)
        ->middleware(RequireSensitiveConfirmationMiddleware::class)
        ->name('activity-logs.export');

    Route::prefix('settings')->group(function () {
        Route::get('jobs', [JobMonitorController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowJobs->value)
            ->name('jobs.index');
        Route::post('jobs/{uuid}/retry', [JobMonitorController::class, 'retry'])
            ->middleware('permission:'.PermissionEnum::CanManageJobs->value)
            ->name('jobs.retry');
        Route::delete('jobs/{uuid}', [JobMonitorController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanManageJobs->value)
            ->name('jobs.destroy');

        Route::get('pending-tool-calls', [PendingToolCallController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanUseAi->value)
            ->name('pending-tool-calls.index');
        Route::post('pending-tool-calls/{pendingToolCall}/approve', [PendingToolCallController::class, 'approve'])
            ->middleware('permission:'.PermissionEnum::CanUseAi->value)
            ->name('pending-tool-calls.approve');
        Route::post('pending-tool-calls/{pendingToolCall}/reject', [PendingToolCallController::class, 'reject'])
            ->middleware('permission:'.PermissionEnum::CanUseAi->value)
            ->name('pending-tool-calls.reject');
    });

    /*
     * File manager API and UI. `can.manage.files` resolves effective file permissions
     * instead of a single enum gate. Static `/files/*` paths are registered before the
     * optional `{folder}` index route so reserved segments are not captured as folder IDs.
     */
    Route::middleware('can.manage.files')->group(function () {
        Route::prefix('files')->name('files.')->group(function () {
            Route::get('list', [FileController::class, 'list'])->name('list');
            Route::get('tags', [FileTagController::class, 'listTags'])->name('tags.index');
            Route::post('folders', [FileController::class, 'createFolder'])->name('folders.store');
            Route::post('upload', [FileUploadController::class, 'upload'])->name('upload');
            Route::post('import-url', [FileUploadController::class, 'importFromUrl'])->name('import-url');
            Route::post('bulk', [FileOrganizationController::class, 'bulk'])->name('bulk');
            Route::post('download', [FileDownloadController::class, 'downloadMany'])->name('download-many');
            Route::get('zips/{jobId}', [FileDownloadController::class, 'downloadPreparedZip'])->name('zips.download');
            Route::delete('trash', [FileTrashController::class, 'emptyTrash'])->name('trash.empty');
            Route::patch('{file}', [FileController::class, 'update'])->name('update');
            Route::post('{file}/replace', [FileUploadController::class, 'replace'])->name('replace');
            Route::post('{file}/copy', [FileOrganizationController::class, 'copy'])->name('copy');
            Route::post('{file}/favorite', [FileFavoriteController::class, 'favorite'])->name('favorite');
            Route::delete('{file}/favorite', [FileFavoriteController::class, 'unfavorite'])->name('unfavorite');
            Route::put('{file}/tags', [FileTagController::class, 'syncTags'])->name('tags');
            Route::get('{file}/download', [FileDownloadController::class, 'download'])->name('download');
            Route::get('{file}/thumbnail', [FileDownloadController::class, 'thumbnail'])->name('thumbnail');
            Route::get('{file}/where-used', [FileController::class, 'whereUsed'])->name('where-used');
            Route::patch('{file}/move', [FileOrganizationController::class, 'move'])->name('move');
            Route::patch('{file}/rename', [FileOrganizationController::class, 'rename'])->name('rename');
            Route::delete('{file}', [FileTrashController::class, 'destroy'])->name('destroy');
            Route::post('{file}/restore', [FileTrashController::class, 'restore'])->name('restore');
            Route::delete('{file}/force', [FileTrashController::class, 'forceDelete'])->name('force-delete');
            Route::post('{file}/attach', [FileAttachmentController::class, 'attach'])->name('attach');
            Route::post('{file}/detach', [FileAttachmentController::class, 'detach'])->name('detach');

            Route::post('uploads/init', [FileChunkUploadController::class, 'initChunkUpload'])->name('uploads.init');
            Route::post('uploads/chunk', [FileChunkUploadController::class, 'uploadChunk'])->name('uploads.chunk');
            Route::post('uploads/complete', [FileChunkUploadController::class, 'completeChunkUpload'])->name('uploads.complete');
            Route::get('uploads/status', [FileChunkUploadController::class, 'uploadStatus'])->name('uploads.status');
        });

        Route::get('files/{folder?}', [FileController::class, 'index'])
            ->whereNumber('folder')
            ->name('files.index');
    });
});
