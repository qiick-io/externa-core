<?php

declare(strict_types=1);

/**
 * Content collection routes: collection CRUD, field schema, and item management.
 *
 * All routes require `auth` and `verified`. Each action is gated by a Spatie
 * `permission:*` middleware alias (super-admin bypasses via Gate::before). A route that reads
 * or changes a collection itself also needs a CollectionPolicy ability on that collection.
 */

use App\Enums\PermissionEnum;
use App\Http\Controllers\Collections\CollectionPackController;
use App\Http\Controllers\Collections\CollectionSingletonContentController;
use App\Http\Controllers\Collections\CollectionSlugController;
use App\Http\Controllers\Collections\CollectionTrashController;
use App\Http\Controllers\Collections\ContentCollectionController;
use App\Http\Controllers\Collections\FieldController;
use App\Http\Controllers\Collections\FieldConvertController;
use App\Http\Controllers\Collections\FieldLayoutController;
use App\Http\Controllers\Collections\FieldPackController;
use App\Http\Controllers\Collections\ItemAiDraftController;
use App\Http\Controllers\Collections\ItemApprovalController;
use App\Http\Controllers\Collections\ItemBoardController;
use App\Http\Controllers\Collections\ItemChatActivityController;
use App\Http\Controllers\Collections\ItemChatAttachmentController;
use App\Http\Controllers\Collections\ItemChatAttachmentTransferController;
use App\Http\Controllers\Collections\ItemChatAttachmentUploadController;
use App\Http\Controllers\Collections\ItemChatController;
use App\Http\Controllers\Collections\ItemChatReactionController;
use App\Http\Controllers\Collections\ItemController;
use App\Http\Controllers\Collections\ItemFieldOptionController;
use App\Http\Controllers\Collections\ItemListController;
use App\Http\Controllers\Collections\ItemLivePreviewDraftController;
use App\Http\Controllers\Collections\ItemPreviewController;
use App\Http\Controllers\Collections\ItemRevisionController;
use App\Http\Controllers\Collections\ItemTrashController;
use App\Http\Controllers\Collections\ItemWorkflowController;
use App\Http\Middleware\EnsureAiItemDraftsEnabledMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])
    // Keep reserved segments, such as /collections/create, out of record bindings.
    ->whereNumber(['collection', 'item', 'field', 'revision', 'message'])
    ->group(function () {
        Route::get('collections', [ContentCollectionController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.index');

        Route::post('collections', [ContentCollectionController::class, 'store'])
            ->middleware('permission:'.PermissionEnum::CanCreateCollections->value)
            ->name('collections.store');

        Route::post('collections/bulk', [CollectionTrashController::class, 'bulk'])
            ->name('collections.bulk');

        Route::post('collections/packs/{pack}', [CollectionPackController::class, 'applyPack'])
            ->middleware('permission:'.PermissionEnum::CanCreateCollections->value)
            ->name('collections.packs.apply');

        Route::get('collections/slug-available', [CollectionSlugController::class, 'checkSlug'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.slug-available');

        Route::get('collections/{collection}', [ContentCollectionController::class, 'show'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.show');

        Route::put('collections/{collection}', [ContentCollectionController::class, 'update'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.update');

        Route::delete('collections/{collection}', [ContentCollectionController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanDeleteCollections->value)
            ->can('deleteDefinition', 'collection')
            ->name('collections.destroy');

        Route::post('collections/{collection}/restore', [CollectionTrashController::class, 'restore'])
            ->middleware('permission:'.PermissionEnum::CanRestoreCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.restore');

        Route::delete('collections/{collection}/force', [CollectionTrashController::class, 'forceDelete'])
            ->middleware('permission:'.PermissionEnum::CanForceDeleteCollections->value)
            ->can('deleteDefinition', 'collection')
            ->name('collections.force-delete');

        Route::put('collections/{collection}/singleton-content', [CollectionSingletonContentController::class, 'upsertSingletonContent'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateItems', 'collection')
            ->name('collections.singleton-content');

        Route::get('collections/{collection}/fields', [FieldController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->can('viewDefinition', 'collection')
            ->name('collections.fields.index');

        Route::get('collections/{collection}/items/new', [ItemController::class, 'newItem'])
            ->middleware('permission:'.PermissionEnum::CanCreateCollections->value)
            ->name('collections.items.new');

        // Registered before `items/{item}` so DELETE does not bind `live-preview-draft` as an item.
        Route::post('collections/{collection}/items/live-preview-draft', [ItemLivePreviewDraftController::class, 'store'])
            ->middleware('permission:'.PermissionEnum::CanCreateCollections->value)
            ->name('collections.items.live-preview-draft.store');

        Route::delete('collections/{collection}/items/live-preview-draft', [ItemLivePreviewDraftController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanCreateCollections->value)
            ->name('collections.items.live-preview-draft.destroy');

        // Off unless AI_ITEM_DRAFTS (404); needs can-use-ai AND ai.draft; createItems / updateItems and
        // the daily AI budget are checked in the form request (#210).
        Route::post('collections/{collection}/items/ai-draft', ItemAiDraftController::class)
            ->middleware([
                EnsureAiItemDraftsEnabledMiddleware::class,
                'permission:'.PermissionEnum::CanUseAi->value,
                'permission:'.PermissionEnum::CanUseAiItemDrafts->value,
                'throttle:20,1',
            ])
            ->name('collections.items.ai-draft');

        Route::get('collections/{collection}/items/options', [ItemFieldOptionController::class, 'fieldOptions'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.field-options');

        Route::get('collections/{collection}/items/kanban-column', [ItemBoardController::class, 'kanbanColumn'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.kanban-column');

        Route::get('collections/{collection}/items/calendar-month', [ItemBoardController::class, 'calendarMonth'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.calendar-month');

        Route::get('collections/{collection}/items/{item}/revisions', [ItemRevisionController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.revisions.index');

        Route::post('collections/{collection}/items/{item}/revisions/{revision}/restore', [ItemRevisionController::class, 'restore'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->name('collections.items.revisions.restore');

        Route::get('collections/{collection}/items/{item}/chat/mentions', [ItemChatActivityController::class, 'mentions'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.mentions');

        Route::put('collections/{collection}/items/{item}/chat/notify', [ItemChatActivityController::class, 'updateNotify'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.notify');

        Route::post('collections/{collection}/items/{item}/chat/read', [ItemChatActivityController::class, 'markRead'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.read');

        Route::post('collections/{collection}/items/{item}/chat/stop-viewing', [ItemChatActivityController::class, 'stopViewing'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.stop-viewing');

        Route::post('collections/{collection}/items/{item}/chat/attachments', [ItemChatAttachmentController::class, 'storeAttachment'])
            ->middleware([
                'permission:'.PermissionEnum::CanShowCollections->value,
                'permission:'.PermissionEnum::CanShowChat->value,
                'module:chat',
            ])
            ->name('collections.items.chat.attachments.store');

        Route::post('collections/{collection}/items/{item}/chat/attachments/uploads/init', [ItemChatAttachmentUploadController::class, 'initAttachmentUpload'])
            ->middleware([
                'permission:'.PermissionEnum::CanShowCollections->value,
                'permission:'.PermissionEnum::CanShowChat->value,
                'module:chat',
            ])
            ->name('collections.items.chat.attachments.uploads.init');

        Route::post('collections/{collection}/items/{item}/chat/attachments/uploads/chunk', [ItemChatAttachmentUploadController::class, 'uploadAttachmentChunk'])
            ->middleware([
                'permission:'.PermissionEnum::CanShowCollections->value,
                'permission:'.PermissionEnum::CanShowChat->value,
                'module:chat',
            ])
            ->name('collections.items.chat.attachments.uploads.chunk');

        Route::post('collections/{collection}/items/{item}/chat/attachments/uploads/complete', [ItemChatAttachmentUploadController::class, 'completeAttachmentUpload'])
            ->middleware([
                'permission:'.PermissionEnum::CanShowCollections->value,
                'permission:'.PermissionEnum::CanShowChat->value,
                'module:chat',
            ])
            ->name('collections.items.chat.attachments.uploads.complete');

        Route::get('collections/{collection}/items/{item}/chat/attachments/uploads/status', [ItemChatAttachmentUploadController::class, 'attachmentUploadStatus'])
            ->middleware([
                'permission:'.PermissionEnum::CanShowCollections->value,
                'permission:'.PermissionEnum::CanShowChat->value,
                'module:chat',
            ])
            ->name('collections.items.chat.attachments.uploads.status');

        Route::get('collections/{collection}/items/{item}/chat/attachments/{attachment}', [ItemChatAttachmentController::class, 'showAttachment'])
            ->whereUuid('attachment')
            ->middleware([
                'permission:'.PermissionEnum::CanShowCollections->value,
                'permission:'.PermissionEnum::CanShowChat->value,
                'module:chat',
            ])
            ->name('collections.items.chat.attachments.show');

        Route::get('collections/{collection}/items/{item}/chat/attachments/{attachment}/preview', [ItemChatAttachmentController::class, 'showAttachmentPreview'])
            ->whereUuid('attachment')
            ->middleware([
                'permission:'.PermissionEnum::CanShowCollections->value,
                'permission:'.PermissionEnum::CanShowChat->value,
                'module:chat',
            ])
            ->name('collections.items.chat.attachments.preview');

        Route::delete('collections/{collection}/items/{item}/chat/attachments/{attachment}', [ItemChatAttachmentController::class, 'destroyAttachment'])
            ->whereUuid('attachment')
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.attachments.destroy');

        Route::post('collections/{collection}/items/{item}/chat/attachments/{attachment}/save-to-files', [ItemChatAttachmentTransferController::class, 'saveToFiles'])
            ->whereUuid('attachment')
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.attachments.save-to-files');

        Route::post('collections/{collection}/items/{item}/chat/attachments/{attachment}/add-to-field', [ItemChatAttachmentTransferController::class, 'addToField'])
            ->whereUuid('attachment')
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->name('collections.items.chat.attachments.add-to-field');

        Route::get('collections/{collection}/items/{item}/chat', [ItemChatController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.index');

        Route::post('collections/{collection}/items/{item}/chat', [ItemChatController::class, 'store'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.store');

        Route::patch('collections/{collection}/items/{item}/chat/{message}', [ItemChatController::class, 'update'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.update');

        Route::delete('collections/{collection}/items/{item}/chat/{message}', [ItemChatController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.destroy');

        Route::put('collections/{collection}/items/{item}/chat/{message}/pin', [ItemChatController::class, 'pin'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.pin');

        Route::post('collections/{collection}/items/{item}/chat/{message}/reactions', [ItemChatReactionController::class, 'react'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.chat.react');

        Route::post('collections/{collection}/items/{item}/publish', [ItemWorkflowController::class, 'publish'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->name('collections.items.publish');

        Route::post('collections/{collection}/items/{item}/submit-for-review', [ItemApprovalController::class, 'submitForReview'])
            ->middleware('permission:'.PermissionEnum::CanSubmitCollections->value)
            ->name('collections.items.submit-for-review');

        Route::post('collections/{collection}/items/{item}/approve', [ItemApprovalController::class, 'approve'])
            ->middleware('permission:'.PermissionEnum::CanApproveCollections->value)
            ->name('collections.items.approve');

        Route::post('collections/{collection}/items/{item}/reject', [ItemApprovalController::class, 'reject'])
            ->middleware('permission:'.PermissionEnum::CanApproveCollections->value)
            ->name('collections.items.reject');

        Route::post('collections/{collection}/items/{item}/discard-draft', [ItemWorkflowController::class, 'discardDraft'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->name('collections.items.discard-draft');

        Route::post('collections/{collection}/items/{item}/schedule', [ItemWorkflowController::class, 'schedule'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->name('collections.items.schedule');

        Route::get('collections/{collection}/items/{item}/preview-as-role', [ItemPreviewController::class, 'previewAsRole'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.preview-as-role');

        Route::get('collections/{collection}/items/{item}/live-preview-url', [ItemPreviewController::class, 'livePreviewUrl'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.live-preview-url');

        Route::put('collections/{collection}/list-columns', [ItemListController::class, 'updateListColumns'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->name('collections.items.list-columns.update');

        Route::get('collections/{collection}/items/export', [ItemListController::class, 'export'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.export');

        Route::get('collections/{collection}/items', [ItemListController::class, 'index'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.index');

        Route::post('collections/{collection}/items', [ItemController::class, 'store'])
            ->middleware('permission:'.PermissionEnum::CanCreateCollections->value)
            ->name('collections.items.store');

        Route::post('collections/{collection}/items/bulk', [ItemTrashController::class, 'bulk'])
            ->name('collections.items.bulk');

        Route::get('collections/{collection}/items/{item}', [ItemController::class, 'show'])
            ->middleware('permission:'.PermissionEnum::CanShowCollections->value)
            ->name('collections.items.show');

        Route::put('collections/{collection}/items/{item}', [ItemController::class, 'update'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->name('collections.items.update');

        Route::delete('collections/{collection}/items/{item}', [ItemController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanDeleteCollections->value)
            ->name('collections.items.destroy');

        Route::post('collections/{collection}/items/{item}/restore', [ItemTrashController::class, 'restore'])
            ->middleware('permission:'.PermissionEnum::CanRestoreCollections->value)
            ->name('collections.items.restore');

        Route::delete('collections/{collection}/items/{item}/force', [ItemTrashController::class, 'forceDelete'])
            ->middleware('permission:'.PermissionEnum::CanForceDeleteCollections->value)
            ->name('collections.items.force-delete');

        Route::post('collections/{collection}/field-packs/{pack}', [FieldPackController::class, 'applyPack'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.field-packs.apply');

        Route::post('collections/{collection}/fields', [FieldController::class, 'store'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.store');

        Route::patch('collections/{collection}/fields/{field}', [FieldController::class, 'update'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.update');

        Route::get('collections/{collection}/fields/{field}/convert-targets', [FieldConvertController::class, 'convertTargets'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.convert-targets');

        Route::post('collections/{collection}/fields/{field}/convert', [FieldConvertController::class, 'convert'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.convert');

        Route::delete('collections/{collection}/fields/{field}', [FieldController::class, 'destroy'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.destroy');

        Route::post('collections/{collection}/fields/reorder', [FieldLayoutController::class, 'reorder'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.reorder');

        Route::post('collections/{collection}/fields/{field}/duplicate', [FieldController::class, 'duplicate'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.duplicate');

        Route::post('collections/{collection}/fields/{field}/toggle-form-visibility', [FieldLayoutController::class, 'toggleFormVisibility'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.toggle-form-visibility');

        Route::post('collections/{collection}/fields/{field}/layout-width', [FieldLayoutController::class, 'updateLayoutWidth'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.fields.update-layout-width');

        Route::put('collections/{collection}/form-layout', [FieldLayoutController::class, 'updateFormLayout'])
            ->middleware('permission:'.PermissionEnum::CanEditCollections->value)
            ->can('updateDefinition', 'collection')
            ->name('collections.form-layout.update');
    });
