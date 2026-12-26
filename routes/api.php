<?php

use App\Http\Controllers\AccountDeletionController;
use App\Http\Controllers\AdminStoryController;
use App\Http\Controllers\ApiRequestLogController;
use App\Http\Controllers\AttendanceCommentController;
use App\Http\Controllers\AttendanceDeviceController;
use App\Http\Controllers\AttendanceDutyController;
use App\Http\Controllers\AttendanceHolidayController;
use App\Http\Controllers\AttendanceLeaveController;
use App\Http\Controllers\AttendanceMappingController;
use App\Http\Controllers\AttendanceReportController;
use App\Http\Controllers\AttendanceScheduleController;
use App\Http\Controllers\AttendanceWebController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\BranchGroupController;
use App\Http\Controllers\BuildingTypeController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientNeedController;
use App\Http\Controllers\ClientNeedStatusController;
use App\Http\Controllers\ClientNeedTypeController;
use App\Http\Controllers\ClientSourceController;
use App\Http\Controllers\ClientTypeController;
use App\Http\Controllers\ConstructionStageController;
use App\Http\Controllers\ContractTypeController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ConversationMessageController;
use App\Http\Controllers\ConversationParticipantController;
use App\Http\Controllers\CrmActivityController;
use App\Http\Controllers\CrmReportController;
use App\Http\Controllers\CrmTaskController;
use App\Http\Controllers\CrmTaskTypeController;
use App\Http\Controllers\DailyReportController;
use App\Http\Controllers\DealController;
use App\Http\Controllers\DealPipelineController;
use App\Http\Controllers\DealStageController;
use App\Http\Controllers\DeveloperController;
use App\Http\Controllers\DeveloperUnitController;
use App\Http\Controllers\DeveloperUnitPhotoController;
use App\Http\Controllers\DocumentTypeController;
use App\Http\Controllers\ExternalAgentController;
use App\Http\Controllers\ExternalPropertyRequestController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\FeatureController;
use App\Http\Controllers\GuestBroadcastAuthController;
use App\Http\Controllers\GuestSupportConversationController;
use App\Http\Controllers\HeatingTypeController;
use App\Http\Controllers\KpiModuleController;
use App\Http\Controllers\KpiPeriodLockController;
use App\Http\Controllers\KpiReportController;
use App\Http\Controllers\KpiRopPlanController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LeadRequestController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\LocationTrackingController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\MotivationController;
use App\Http\Controllers\MyReminderController;
use App\Http\Controllers\NewBuildingBlockController;
use App\Http\Controllers\NewBuildingController;
use App\Http\Controllers\NewBuildingPhotoController;
use App\Http\Controllers\NewBuildingPlanController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ParkingTypeController;
use App\Http\Controllers\PropertyController;
use App\Http\Controllers\PropertyControlReportController;
use App\Http\Controllers\PropertyLiquidityController;
use App\Http\Controllers\PropertyPhotoController;
use App\Http\Controllers\PropertyReportController;
use App\Http\Controllers\PropertyStatusController;
use App\Http\Controllers\PropertyTypeController;
use App\Http\Controllers\PublicRealtorController;
use App\Http\Controllers\PublicTeamController;
use App\Http\Controllers\PushHealthController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ReelController;
use App\Http\Controllers\ReferenceCatalogController;
use App\Http\Controllers\RepairTypeController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SelectionController;
use App\Http\Controllers\StoryController;
use App\Http\Controllers\SupportConversationController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\SmsCampaignController;
use App\Http\Controllers\TelegramAuthController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/bigu.php';

// --- ПИНГ ---
Route::get('/ping', fn () => response()->json(['message' => 'API works']));
Route::get('/push/health', PushHealthController::class)->middleware('throttle:20,1');

// --- ПУБЛИЧНЫЕ ---
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth-verify');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-password');
Route::post('/sms/request', [AuthController::class, 'requestSmsCode'])->middleware('throttle:auth-issue');
Route::post('/sms/verify', [AuthController::class, 'verifySmsCode'])->middleware('throttle:auth-verify');
Route::post('/password/reset/request', [AuthController::class, 'requestPasswordResetCode'])->middleware('throttle:auth-issue');
Route::post('/password/reset/confirm', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-verify');
Route::post('/telegram/auth/login', [TelegramAuthController::class, 'login'])->middleware('throttle:auth-password');
Route::post('/lead-requests', [LeadRequestController::class, 'store'])->middleware('throttle:20,1');

Route::get('/properties', [PropertyController::class, 'index']);
Route::get('/properties/count', [PropertyController::class, 'count']);
Route::get('/feed/properties/stats', [PropertyController::class, 'stats']);
Route::get('/properties/map', [PropertyController::class, 'map']);
Route::get('/properties/search', [PropertyController::class, 'search']);
Route::get('/properties/{property}', [PropertyController::class, 'show'])->whereNumber('property');
Route::get('/properties/{property}/similar', [PropertyController::class, 'similar'])->whereNumber('property');
Route::get('/properties/{property}/liquidity', [PropertyLiquidityController::class, 'show'])->whereNumber('property');
Route::post('/properties/{property}/contact-click', [\App\Http\Controllers\PropertyContactAnalyticsController::class, 'track'])->whereNumber('property')->middleware('throttle:60,1');
Route::post('/properties/{property}/view', [PropertyController::class, 'trackView'])->whereNumber('property')->middleware('throttle:30,1');
Route::get('/properties/{property}/reels', [ReelController::class, 'propertyIndex'])->middleware('rop.branch.scope');
Route::get('/reels', [ReelController::class, 'index'])->middleware('rop.branch.scope');
Route::get('/reels/{id}', [ReelController::class, 'show'])->whereNumber('id')->middleware('rop.branch.scope');
Route::post('/reels/{reel}/view', [ReelController::class, 'trackView'])->middleware('throttle:30,1');
Route::post('/reels/{reel}/like', [ReelController::class, 'like'])->middleware('throttle:60,1');
Route::delete('/reels/{reel}/like', [ReelController::class, 'unlike'])->middleware('throttle:60,1');
Route::get('/reels/{reel}/like-status', [ReelController::class, 'likeStatus'])->middleware('throttle:60,1');

Route::get('/property-types', [PropertyTypeController::class, 'index']);
Route::get('/property-statuses', [PropertyStatusController::class, 'index']);
Route::get('/locations', [LocationController::class, 'index']);
Route::get('/locations/{location}/districts', [LocationController::class, 'districts'])->whereNumber('location');
Route::get('/building-types', [BuildingTypeController::class, 'index']);
Route::get('/parking-types', [ParkingTypeController::class, 'index']);
Route::get('/heating-types', [HeatingTypeController::class, 'index']);
Route::get('/repair-types', [RepairTypeController::class, 'index']);
Route::get('/contract-types', [ContractTypeController::class, 'index']);
Route::get('/document-types', [DocumentTypeController::class, 'index']);
Route::get('/branches', [BranchController::class, 'index']);
Route::get('/client-types', [ClientTypeController::class, 'index']);
Route::get('/client-sources', [ClientSourceController::class, 'index']);
Route::get('/client-need-types', [ClientNeedTypeController::class, 'index']);
Route::get('/client-need-statuses', [ClientNeedStatusController::class, 'index']);

Route::get('/user/agents', [UserController::class, 'agents']);
Route::get('/public/realtors/{id}', [PublicRealtorController::class, 'show'])->whereNumber('id');
Route::get('/public/team', [PublicTeamController::class, 'index']);
Route::get('/public/team/hall-of-fame', [PublicTeamController::class, 'hallOfFame']);
Route::get('/stories/feed', [StoryController::class, 'feed']);
Route::get('/stories/{story}', [StoryController::class, 'show'])->whereNumber('story');
Route::post('/stories/{story}/view', [StoryController::class, 'trackView'])->whereNumber('story')->middleware('throttle:120,1');
Route::post('/reviews/request-code', [ReviewController::class, 'requestCode'])->middleware('throttle:auth-issue');
Route::get('/agents/{agent}/reviews', [ReviewController::class, 'index'])->whereNumber('agent');
Route::post('/agents/{agent}/reviews', [ReviewController::class, 'store'])->middleware('throttle:auth-verify')->whereNumber('agent');

Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
    Route::get('/settings/sale-commission', [\App\Http\Controllers\SaleCommissionSettingsController::class, 'show']);
    Route::put('/settings/sale-commission', [\App\Http\Controllers\SaleCommissionSettingsController::class, 'update']);
    Route::post('/telegram/auth/dismiss-link-prompt', [TelegramAuthController::class, 'dismissLinkPrompt']);
    Route::get('/rbac', [\App\Http\Controllers\RolePermissionController::class, 'index']);
    Route::put('/rbac/roles/{role}', [\App\Http\Controllers\RolePermissionController::class, 'update']);
    Route::get('/rbac/roles/{role}/history', [\App\Http\Controllers\RolePermissionController::class, 'history']);
    Route::get('/client-catalog/groups', [\App\Http\Controllers\ClientCatalogController::class, 'groups']);
    Route::post('/client-catalog/{clientId}/notes', [\App\Http\Controllers\ClientCatalogController::class, 'storeNote'])->whereNumber('clientId');
    Route::delete('/client-catalog/{clientId}', [\App\Http\Controllers\ClientCatalogController::class, 'destroy'])->whereNumber('clientId');
    Route::get('/client-catalog/counts', [\App\Http\Controllers\ClientCatalogController::class, 'counts']);
    Route::get('/client-catalog', [\App\Http\Controllers\ClientCatalogController::class, 'index']);
    Route::get('/client-catalog/claim-status', [\App\Http\Controllers\ClientCatalogController::class, 'claimStatus']);
    Route::get('/client-catalog/mine', [\App\Http\Controllers\ClientCatalogController::class, 'mine']);
    Route::post('/client-catalog/{clientId}/claim', [\App\Http\Controllers\ClientCatalogController::class, 'claim'])->whereNumber('clientId');
    Route::post('/client-catalog/{clientId}/needs', [\App\Http\Controllers\ClientNeedController::class, 'storeFromCatalog'])->whereNumber('clientId');
    Route::get('/external-request-photos/{photo}', [\App\Http\Controllers\ExternalRequestMediaController::class, 'show'])
        ->whereNumber('photo')->name('external-request-photo');
    Route::get('/employee-transfer-destinations', [\App\Http\Controllers\EmployeeGroupTransferController::class, 'destinations']);
    Route::get('/users/{user}/group-transfer', [\App\Http\Controllers\EmployeeGroupTransferController::class, 'preview'])->whereNumber('user');
    Route::post('/users/{user}/group-transfer', [\App\Http\Controllers\EmployeeGroupTransferController::class, 'store'])->whereNumber('user');
    Route::get('/group-transfers/{type}/{id}', [\App\Http\Controllers\GroupTransferController::class, 'preview'])->whereNumber('id');
    Route::post('/group-transfers/{type}/{id}', [\App\Http\Controllers\GroupTransferController::class, 'store'])->whereNumber('id');
    Route::get('/group-access/review', [\App\Http\Controllers\GroupAccessReviewController::class, 'index']);
    Route::get('/me/access-scope', [\App\Http\Controllers\RopGroupAccessController::class, 'me']);
    Route::get('/users/{ropId}/supervised-groups', [\App\Http\Controllers\RopGroupAccessController::class, 'show'])->whereNumber('ropId');
    Route::put('/users/{ropId}/supervised-groups', [\App\Http\Controllers\RopGroupAccessController::class, 'update'])->whereNumber('ropId');
    Route::prefix('admin/catalogs')->group(function () {
        Route::get('/{catalog}/{item}/usage', [ReferenceCatalogController::class, 'usage'])
            ->where('catalog', '[a-z0-9-]+')
            ->whereNumber('item');
        Route::get('/{catalog}/{item}/replacements', [ReferenceCatalogController::class, 'replacements'])
            ->where('catalog', '[a-z0-9-]+')
            ->whereNumber('item');
        Route::post('/{catalog}/{item}/merge', [ReferenceCatalogController::class, 'merge'])
            ->where('catalog', '[a-z0-9-]+')
            ->whereNumber('item');
        Route::delete('/{catalog}/{item}', [ReferenceCatalogController::class, 'destroy'])
            ->where('catalog', '[a-z0-9-]+')
            ->whereNumber('item');
    });

    Route::prefix('location-tracking')->group(function () {
        Route::get('/me/policy', [LocationTrackingController::class, 'policy']);
        Route::put('/me/device', [LocationTrackingController::class, 'upsertDevice']);
        Route::post('/me/points', [LocationTrackingController::class, 'storePoints'])->middleware('throttle:120,1');
        Route::post('/me/status', [LocationTrackingController::class, 'storeStatus']);
        Route::get('/me/current', [LocationTrackingController::class, 'myCurrent']);
        Route::get('/available-users', [LocationTrackingController::class, 'availableUsers']);
        Route::get('/watchlist', [LocationTrackingController::class, 'watchlist']);
        Route::put('/watchlist', [LocationTrackingController::class, 'updateWatchlist']);
        Route::get('/map', [LocationTrackingController::class, 'map']);
        Route::get('/users/{user}/history', [LocationTrackingController::class, 'history'])->whereNumber('user');
        Route::get('/admin/users/{user}/settings', [LocationTrackingController::class, 'settings'])->whereNumber('user');
        Route::patch('/admin/users/{user}/settings', [LocationTrackingController::class, 'updateSettings'])->whereNumber('user');
    });

    Route::prefix('attendance')->group(function () {
        Route::get('/exclusions', [\App\Http\Controllers\AttendanceExclusionController::class, 'index']);
        Route::patch('/exclusions/{user}', [\App\Http\Controllers\AttendanceExclusionController::class, 'update'])->whereNumber('user');
        Route::get('/presence', [AttendanceWebController::class, 'presence']);
        Route::get('/matrix', [AttendanceWebController::class, 'matrix']);
        Route::get('/hr-report', [AttendanceReportController::class, 'hrReport']);
        Route::get('/devices', [AttendanceDeviceController::class, 'index']);
        Route::post('/devices', [AttendanceDeviceController::class, 'store']);
        Route::patch('/devices/{device}', [AttendanceDeviceController::class, 'update']);
        Route::get('/access', [AttendanceWebController::class, 'access']);
        Route::get('/mapping-devices', [AttendanceMappingController::class, 'devices']);
        Route::get('/mapping-users', [AttendanceMappingController::class, 'users']);
        Route::get('/device-users', [AttendanceMappingController::class, 'index']);
        Route::put('/device-users', [AttendanceMappingController::class, 'upsert']);
        Route::delete('/device-users/{mapping}', [AttendanceMappingController::class, 'destroy'])->whereNumber('mapping');
        Route::get('/events', [AttendanceReportController::class, 'events']);
        Route::get('/daily', [AttendanceReportController::class, 'daily']);
        Route::get('/me', [AttendanceReportController::class, 'me']);
        Route::get('/users/{user}/daily', [AttendanceReportController::class, 'userDaily'])->whereNumber('user');
        Route::get('/users/{user}/days/{date}', [AttendanceWebController::class, 'day'])
            ->whereNumber('user')->where('date', '\\d{4}-\\d{2}-\\d{2}');
        Route::put('/users/{user}/days/{date}/comment', [AttendanceCommentController::class, 'upsert'])
            ->whereNumber('user')->where('date', '\\d{4}-\\d{2}-\\d{2}');
        Route::delete('/users/{user}/days/{date}/comment', [AttendanceCommentController::class, 'destroy'])
            ->whereNumber('user')->where('date', '\\d{4}-\\d{2}-\\d{2}');
        Route::get('/unmapped-events', [AttendanceReportController::class, 'unmapped']);
        Route::delete('/unmapped-events', [\App\Http\Controllers\AttendanceUnmappedEventController::class, 'destroy']);
        Route::post('/events/reprocess', [AttendanceReportController::class, 'reprocess']);
        Route::get('/export', [AttendanceReportController::class, 'export']);
        Route::get('/users/{user}/schedule', [AttendanceScheduleController::class, 'show'])->whereNumber('user');
        Route::put('/users/{user}/schedule', [AttendanceScheduleController::class, 'update'])->whereNumber('user');
        Route::get('/schedule', [AttendanceScheduleController::class, 'showGlobal']);
        Route::put('/schedule', [AttendanceScheduleController::class, 'updateGlobal']);
        Route::get('/users/{user}/leaves', [AttendanceLeaveController::class, 'index'])->whereNumber('user');
        Route::post('/users/{user}/leaves', [AttendanceLeaveController::class, 'store'])->whereNumber('user');
        Route::delete('/users/{user}/leaves/{leave}', [AttendanceLeaveController::class, 'destroy'])
            ->whereNumber('user')->whereNumber('leave');
        Route::get('/users/{user}/duties', [AttendanceDutyController::class, 'index'])->whereNumber('user');
        Route::post('/users/{user}/duties', [AttendanceDutyController::class, 'store'])->whereNumber('user');
        Route::delete('/users/{user}/duties/{duty}', [AttendanceDutyController::class, 'destroy'])
            ->whereNumber('user')->whereNumber('duty');
        Route::get('/holidays', [AttendanceHolidayController::class, 'index']);
        Route::post('/holidays', [AttendanceHolidayController::class, 'store']);
        Route::put('/holidays/{holiday}', [AttendanceHolidayController::class, 'update'])->whereNumber('holiday');
        Route::delete('/holidays/{holiday}', [AttendanceHolidayController::class, 'destroy'])->whereNumber('holiday');
    });

    Route::get('/mobile/clients/filters', [ClientController::class, 'mobileFilters']);

    Route::get('/external-agents', [ExternalAgentController::class, 'index']);
    Route::post('/external-agents', [ExternalAgentController::class, 'store'])->middleware('throttle:30,60');

    Route::prefix('external/property-requests')->group(function () {
        Route::get('/', [ExternalPropertyRequestController::class, 'myIndex']);
        Route::post('/', [ExternalPropertyRequestController::class, 'myStore'])->middleware('throttle:30,60');
        Route::get('/stats', [ExternalPropertyRequestController::class, 'myStats']);
        Route::get('/{externalPropertyRequest}', [ExternalPropertyRequestController::class, 'myShow'])->whereNumber('externalPropertyRequest');
        Route::patch('/{externalPropertyRequest}', [ExternalPropertyRequestController::class, 'myUpdate'])->whereNumber('externalPropertyRequest');
        Route::post('/{externalPropertyRequest}/submit', [ExternalPropertyRequestController::class, 'mySubmit'])->whereNumber('externalPropertyRequest');
        Route::post('/{externalPropertyRequest}/photos', [ExternalPropertyRequestController::class, 'myStorePhoto'])
            ->middleware('throttle:60,60')
            ->whereNumber('externalPropertyRequest');
        Route::delete('/{externalPropertyRequest}/photos/{photo}', [ExternalPropertyRequestController::class, 'myDestroyPhoto'])
            ->whereNumber('externalPropertyRequest')
            ->whereNumber('photo');
    });

    Route::prefix('external-agent-requests')->group(function () {
        Route::get('/', [ExternalPropertyRequestController::class, 'internalIndex']);
        Route::get('/stats', [ExternalPropertyRequestController::class, 'internalStats']);
        Route::get('/leaderboard', [ExternalPropertyRequestController::class, 'internalLeaderboard']);
        Route::get('/{externalPropertyRequest}', [ExternalPropertyRequestController::class, 'internalShow'])->whereNumber('externalPropertyRequest');
        Route::patch('/{externalPropertyRequest}/assign', [ExternalPropertyRequestController::class, 'assign'])->whereNumber('externalPropertyRequest');
        Route::patch('/{externalPropertyRequest}/status', [ExternalPropertyRequestController::class, 'changeStatus'])->whereNumber('externalPropertyRequest');
        Route::get('/{externalPropertyRequest}/prefill', [ExternalPropertyRequestController::class, 'prefill'])->whereNumber('externalPropertyRequest');
        Route::post('/{externalPropertyRequest}/convert', [ExternalPropertyRequestController::class, 'convert'])->whereNumber('externalPropertyRequest')->middleware('moderation.idempotent');
    });
});

Route::middleware('auth:sanctum')->post('/user/account-deletion', [AccountDeletionController::class, 'destroy']);

Route::middleware(['auth:sanctum', 'active.user'])->group(function () {
    Route::get('admin/developers', [DeveloperController::class, 'adminIndex']);
    Route::get('admin/developers/{developer}', [DeveloperController::class, 'adminShow']);
});

// --- Новостройки (public index/show + ВЛОЖЕННЫЕ index/show) ---
Route::scopeBindings()->group(function () {
    Route::apiResource('developers', DeveloperController::class)->only(['index', 'show']);
    Route::apiResource('construction-stages', ConstructionStageController::class)->only(['index', 'show']);
    Route::apiResource('materials', MaterialController::class)->only(['index', 'show']);
    Route::apiResource('features', FeatureController::class)->only(['index', 'show']);
    Route::apiResource('tags', TagController::class)->only(['index', 'show']);

    Route::get('new-buildings/plans', [NewBuildingPlanController::class, 'index']);
    Route::get('new-buildings/map', [NewBuildingController::class, 'map']);
    Route::get('residential-sitemap', \App\Http\Controllers\ResidentialSitemapController::class);
    Route::get('property-sitemap', \App\Http\Controllers\PropertySitemapController::class);
    Route::get('new-buildings/{new_building}/unit-facets', [DeveloperUnitController::class, 'facets']);
    Route::get('new-buildings/{new_building}/availability-grid', [DeveloperUnitController::class, 'grid']);
    Route::get('residential-media/{kind}/{record}/{variant}', [\App\Http\Controllers\ResidentialMediaController::class, 'show'])->whereIn('kind', ['building-photos', 'unit-photos', 'layouts', 'floor-plans'])->whereNumber('record')->whereIn('variant', ['preview', 'original', 'w320', 'w640', 'w960', 'w1600'])->name('residential.media');
    Route::post('favorites/resolve', [\App\Http\Controllers\TypedFavoriteController::class, 'resolve'])->middleware('throttle:60,1');
    Route::get('new-buildings/{new_building}/entrances', [\App\Http\Controllers\ResidentialStructureController::class, 'entrances']);
    Route::get('new-buildings/{new_building}/similar', [\App\Http\Controllers\ResidentialSimilarController::class, 'buildings']);
    Route::get('new-buildings/{new_building}/reviews', [\App\Http\Controllers\ResidentialReviewController::class, 'index']);
    Route::get('payment-programs', [\App\Http\Controllers\PaymentProgramController::class, 'index']);
    Route::get('new-buildings/{new_building}/content', [\App\Http\Controllers\ResidentialContentController::class, 'index']);
    Route::get('new-buildings/{new_building}/payment-programs', [\App\Http\Controllers\PaymentProgramController::class, 'index']);
    Route::post('payment-programs/{program}/quote', [\App\Http\Controllers\PaymentProgramController::class, 'quote'])->whereNumber('program')->middleware('throttle:60,1');
    Route::get('new-buildings/{new_building}/units/{unit}/similar', [\App\Http\Controllers\ResidentialSimilarController::class, 'units'])->whereNumber('unit');
    Route::get('new-buildings/{new_building}/masterplan', [\App\Http\Controllers\ResidentialPlanController::class, 'masterplan']);
    Route::get('new-buildings/{new_building}/units/{unit}/floor-plan', [\App\Http\Controllers\ResidentialPlanController::class, 'floor']);
    Route::apiResource('new-buildings', NewBuildingController::class)->only(['index', 'show']);

    // blocks (полностью вложенные; публично index/show)
    Route::apiResource('new-buildings.blocks', NewBuildingBlockController::class)->only(['index', 'show'])->middleware(\App\Http\Middleware\ResidentialResourceAccess::class);

    // units (полностью вложенные; публично index/show)
    Route::apiResource('new-buildings.units', DeveloperUnitController::class)->only(['index', 'show']);

    // ФОТО новостройки (полностью вложенные; публично index)
    Route::get('new-buildings/{new_building}/photos', [NewBuildingPhotoController::class, 'index'])->middleware(\App\Http\Middleware\ResidentialResourceAccess::class);
    Route::get('new-buildings/{new_building}/units/{unit}/photos', [DeveloperUnitPhotoController::class, 'index'])->middleware(\App\Http\Middleware\ResidentialResourceAccess::class);
});

// история чата (публично)
Route::get('/chat/history', [ChatController::class, 'history']);

Route::prefix('guest-support')
    ->middleware('guest.support.request')
    ->group(function () {
        Route::post('/broadcasting/auth', GuestBroadcastAuthController::class)
            ->name('guest-support.broadcasting.auth')
            ->middleware('throttle:guest-support-read');
        Route::get('/conversations', [GuestSupportConversationController::class, 'index'])
            ->middleware('throttle:guest-support-read');
        Route::post('/conversations', [GuestSupportConversationController::class, 'store'])
            ->middleware('throttle:guest-support-create');
        Route::get('/conversations/{conversation}', [GuestSupportConversationController::class, 'show'])
            ->middleware('throttle:guest-support-read');
        Route::get('/conversations/{conversation}/messages', [GuestSupportConversationController::class, 'messages'])
            ->middleware('throttle:guest-support-read');
        Route::post('/conversations/{conversation}/messages', [GuestSupportConversationController::class, 'storeMessage'])
            ->middleware('throttle:guest-support-message');
    });

// --- ЗАЩИЩЁННЫЕ ---
Route::middleware(['auth:sanctum', 'active.user', 'daily.report'])->group(function () {
    Route::get('/me/reminders/daily-report', [MyReminderController::class, 'showDailyReport']);
    Route::put('/me/reminders/daily-report', [MyReminderController::class, 'updateDailyReport']);
    Route::get('/kpi/daily/my-progress', [KpiModuleController::class, 'myDailyProgress']);
    Route::get('/kpi/daily/my-report', [DailyReportController::class, 'myReport']);
    Route::put('/kpi/daily/my-report/draft', [DailyReportController::class, 'saveMyReportDraft']);
    Route::post('/kpi/daily/my-report', [DailyReportController::class, 'submitMyReport']);
    Route::get('/kpi/daily/report', [DailyReportController::class, 'scopeReport'])->middleware('rop.branch.scope');
    Route::patch('/kpi/daily/report', [DailyReportController::class, 'updateScopeReport'])->middleware('rop.branch.scope');

    Route::get('/user/profile', [UserController::class, 'profile']);
    Route::put('/user/profile', [UserController::class, 'updateProfile']);
    Route::patch('/user/profile', [UserController::class, 'updateProfile']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/daily-reports/status', [DailyReportController::class, 'status']);
    Route::get('/daily-reports/my', [DailyReportController::class, 'my']);
    Route::get('/daily-reports/my/{date}', [DailyReportController::class, 'showMine']);
    Route::get('/daily-reports', [DailyReportController::class, 'index'])->middleware('rop.branch.scope');
    Route::get('/kpi-reports', [KpiReportController::class, 'index'])->middleware('rop.branch.scope');
    Route::get('/motivation/rules', [MotivationController::class, 'rules']);
    Route::get('/motivation/my-overview', [MotivationController::class, 'myOverview']);
    Route::post('/motivation/rules', [MotivationController::class, 'storeRule']);
    Route::patch('/motivation/rules/{rule}', [MotivationController::class, 'updateRule']);
    Route::get('/motivation/achievements', [MotivationController::class, 'achievements']);
    Route::post('/motivation/recalculate', [MotivationController::class, 'recalculate']);
    Route::post('/motivation/achievements/{achievement}/transition', [MotivationController::class, 'transition']);
    Route::get('/motivation/achievements/{achievement}/history', [MotivationController::class, 'history']);
    Route::post('/motivation/reward-issues/{achievement}/assign', [MotivationController::class, 'assignRewardIssue']);
    Route::patch('/motivation/reward-issues/{rewardIssue}', [MotivationController::class, 'updateRewardIssue']);
    Route::get('/kpi/planning/catalog', [\App\Http\Controllers\KpiPlanningController::class, 'catalog']);
    Route::get('/kpi/planning/readiness', [\App\Http\Controllers\KpiPlanningController::class, 'readiness']);
    Route::get('/kpi/planning/roster', [\App\Http\Controllers\KpiPlanningController::class, 'roster']);
    Route::post('/kpi/planning/bulk-goals/preview', [\App\Http\Controllers\KpiPlanningController::class, 'bulkPreview']);
    Route::post('/kpi/planning/bulk-goals/publish', [\App\Http\Controllers\KpiPlanningController::class, 'bulkPublish']);
    Route::get('/kpi/planning/drafts', [\App\Http\Controllers\KpiPlanningController::class, 'drafts']);
    Route::post('/kpi/planning/drafts', [\App\Http\Controllers\KpiPlanningController::class, 'save']);
    Route::put('/kpi/planning/drafts/{draft}', [\App\Http\Controllers\KpiPlanningController::class, 'save'])->whereNumber('draft');
    Route::post('/kpi/planning/drafts/{draft}/preview', [\App\Http\Controllers\KpiPlanningController::class, 'preview'])->whereNumber('draft');
    Route::post('/kpi/planning/drafts/{draft}/publish', [\App\Http\Controllers\KpiPlanningController::class, 'publish'])->whereNumber('draft');
    Route::post('/kpi/planning/copy-month', [\App\Http\Controllers\KpiPlanningController::class, 'copyMonth']);
    Route::get('/agent-search', [PropertyController::class, 'workspaceSearch']);
    Route::get('/agent-dashboard', \App\Http\Controllers\AgentDashboardController::class);
    Route::prefix('agent-ratings')->controller(\App\Http\Controllers\AgentRatingController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/participants', 'participants');
        Route::get('/rules', 'rules');
        Route::get('/sources', 'sources');
        Route::get('/directory', [\App\Http\Controllers\AgentRatingController::class, 'directory']);
        Route::get('/period-history', 'history');
        Route::post('/period-close', 'close');
        Route::post('/sources/{source}/link', [\App\Http\Controllers\AgentRatingController::class, 'link'])->whereNumber('source');
        Route::post('/sources/{source}/revisions', 'draft')->whereNumber('source');
        Route::post('/revisions/{revision}/confirm', 'confirm')->whereNumber('revision');
        Route::get('/{agent}/breakdown', 'breakdown')->whereNumber('agent');
    });

    Route::get('/kpi/results', [\App\Http\Controllers\KpiResultController::class, 'index']);
    Route::get('/kpi/results/goals', [\App\Http\Controllers\KpiResultController::class, 'goals']);
    Route::post('/kpi/results/goals', [\App\Http\Controllers\KpiResultController::class, 'publish'])->middleware('rop.branch.scope');
    Route::post('/kpi/results/close', [\App\Http\Controllers\KpiResultController::class, 'close'])->middleware('rop.branch.scope');
    Route::post('/kpi/results/adjust', [\App\Http\Controllers\KpiResultController::class, 'adjust'])->middleware('rop.branch.scope');
    Route::get('/kpi/results/period-history', [\App\Http\Controllers\KpiResultController::class, 'periodHistory']);
    Route::get('/kpi-plans', [KpiModuleController::class, 'plans']);
    Route::patch('/kpi-plans', [KpiModuleController::class, 'updatePlans'])->middleware('rop.branch.scope');
    Route::get('/kpi/plans', [KpiModuleController::class, 'plans'])->middleware('rop.branch.scope');
    Route::get('/kpi/plans/common', [KpiModuleController::class, 'commonPlans'])->middleware('rop.branch.scope');
    Route::get('/kpi/plans/common/{planId}', [KpiModuleController::class, 'showCommonPlan'])->middleware('rop.branch.scope');
    Route::put('/kpi/plans/common', [KpiModuleController::class, 'upsertCommonPlans'])->middleware('rop.branch.scope');
    Route::patch('/kpi/plans/common', [KpiModuleController::class, 'upsertCommonPlans'])->middleware('rop.branch.scope');
    Route::post('/kpi/plans/common/apply-to-users', [KpiModuleController::class, 'applyCommonPlansToUsers'])->middleware('rop.branch.scope');
    Route::get('/kpi/plans/list', [KpiModuleController::class, 'listPlans'])->middleware('rop.branch.scope');
    Route::get('/kpi/reports/presentation', [KpiModuleController::class, 'reportPresentation']);
    Route::get('/kpi/reports/users', [KpiModuleController::class, 'reportUsers']);
    Route::get('/kpi/plans/users', [KpiModuleController::class, 'planUsers']);
    Route::get('/kpi/plans/roles', [KpiModuleController::class, 'planRoles']);
    Route::get('/kpi/plans/eligible-users', [KpiModuleController::class, 'eligibleUsers'])->middleware('rop.branch.scope');
    Route::post('/kpi/plans/bulk-upsert', [KpiModuleController::class, 'bulkUpsertUserPlans'])->middleware('rop.branch.scope');
    Route::get('/kpi/rop-plans', [KpiRopPlanController::class, 'index'])->middleware('rop.branch.scope');
    Route::get('/kpi/rop-plans/{id}', [KpiRopPlanController::class, 'show'])->middleware('rop.branch.scope');
    Route::post('/kpi/rop-plans', [KpiRopPlanController::class, 'store'])->middleware('rop.branch.scope');
    Route::patch('/kpi/rop-plans/{id}', [KpiRopPlanController::class, 'update'])->middleware('rop.branch.scope');
    Route::post('/kpi/rop-plans/{id}/copy', [KpiRopPlanController::class, 'copy'])->middleware('rop.branch.scope');
    Route::get('/kpi/plans/{planId}', [KpiModuleController::class, 'showPlan'])->middleware('rop.branch.scope');
    Route::put('/kpi/plans/{userId}', [KpiModuleController::class, 'updateUserPlans'])->middleware('rop.branch.scope');
    Route::patch('/kpi/plans/{userId}', [KpiModuleController::class, 'updateUserPlans'])->middleware('rop.branch.scope');
    Route::get('/kpi/daily', [KpiModuleController::class, 'daily'])->middleware(['rop.branch.scope', 'kpi.performance']);
    Route::post('/kpi/daily', [KpiModuleController::class, 'upsertDaily']);
    Route::get('/kpi/weekly', [KpiModuleController::class, 'weekly'])->middleware(['rop.branch.scope', 'kpi.performance']);
    Route::get('/kpi/weekly-daily', [KpiModuleController::class, 'weeklyDaily'])->middleware('rop.branch.scope');
    Route::get('/kpi/monthly', [KpiModuleController::class, 'monthly'])->middleware(['rop.branch.scope', 'kpi.performance']);
    Route::get('/kpi/dashboard', [KpiModuleController::class, 'dashboard'])->middleware('rop.branch.scope');
    Route::get('/kpi/dashboard/debug', [KpiModuleController::class, 'dashboardDebug'])->middleware('rop.branch.scope');
    Route::get('/kpi/metric-mapping', [KpiModuleController::class, 'metricMapping'])->middleware('rop.branch.scope');
    Route::get('/crm/task-types', [CrmTaskTypeController::class, 'index']);
    Route::get('/crm/tasks', [CrmTaskController::class, 'index'])->middleware('rop.branch.scope');
    Route::post('/crm/tasks', [CrmTaskController::class, 'store'])->middleware('rop.branch.scope');
    Route::put('/crm/tasks/{crmTask}', [CrmTaskController::class, 'update'])->middleware('rop.branch.scope');
    Route::patch('/crm/tasks/{crmTask}', [CrmTaskController::class, 'update'])->middleware('rop.branch.scope');
    Route::post('/kpi-period-locks', [KpiPeriodLockController::class, 'lock'])->middleware('rop.branch.scope');
    Route::post('/kpi-adjustments', [KpiModuleController::class, 'createAdjustment'])->middleware('rop.branch.scope');
    Route::get('/kpi-adjustments', [KpiModuleController::class, 'adjustments'])->middleware('rop.branch.scope');
    Route::get('/kpi/adjustments', [KpiModuleController::class, 'adjustments'])->middleware('rop.branch.scope');
    Route::post('/kpi/adjustments', [KpiModuleController::class, 'createAdjustment'])->middleware('rop.branch.scope');
    Route::get('/kpi/adjustments/meta', [KpiModuleController::class, 'adjustmentMeta'])->middleware('rop.branch.scope');
    Route::get('/kpi/adjustments/users', [KpiModuleController::class, 'adjustmentUsers']);
    Route::get('/kpi/adjustments/entities', [KpiModuleController::class, 'adjustmentEntities'])->middleware('rop.branch.scope');
    Route::get('/kpi/integrations/status', [KpiModuleController::class, 'integrationsStatus'])->middleware('rop.branch.scope');
    Route::get('/kpi/ops/integrations/status', [KpiModuleController::class, 'integrationsStatus'])->middleware('rop.branch.scope');
    Route::get('/kpi/telegram-reports/config', [KpiModuleController::class, 'telegramConfig'])->middleware('rop.branch.scope');
    Route::patch('/kpi/telegram-reports/config', [KpiModuleController::class, 'updateTelegramConfig'])->middleware('rop.branch.scope');
    Route::get('/kpi/ops/telegram/config', [KpiModuleController::class, 'telegramConfig'])->middleware('rop.branch.scope');
    Route::patch('/kpi/ops/telegram/config', [KpiModuleController::class, 'updateTelegramConfig'])->middleware('rop.branch.scope');
    Route::get('/kpi/quality/issues', [KpiModuleController::class, 'qualityIssues'])->middleware('rop.branch.scope');
    Route::get('/kpi/ops/quality/issues', [KpiModuleController::class, 'qualityIssues'])->middleware('rop.branch.scope');
    Route::get('/kpi/early-risk-alerts', [KpiModuleController::class, 'earlyRiskAlerts'])->middleware('rop.branch.scope');
    Route::get('/kpi/ops/early-risk-alerts', [KpiModuleController::class, 'earlyRiskAlerts'])->middleware('rop.branch.scope');
    Route::patch('/kpi/early-risk-alerts/status', [KpiModuleController::class, 'updateEarlyRiskStatus'])->middleware('rop.branch.scope');
    Route::patch('/kpi/ops/early-risk-alerts/status', [KpiModuleController::class, 'updateEarlyRiskStatus'])->middleware('rop.branch.scope');
    Route::get('/kpi/period-contract', [KpiModuleController::class, 'periodContract'])->middleware('rop.branch.scope');
    Route::get('/kpi/ops/period-contract', [KpiModuleController::class, 'periodContract'])->middleware('rop.branch.scope');
    Route::get('/kpi/acceptance-runs', [KpiModuleController::class, 'acceptanceRuns'])->middleware('rop.branch.scope');
    Route::get('/kpi/ops/acceptance-runs', [KpiModuleController::class, 'acceptanceRuns'])->middleware('rop.branch.scope');
    Route::get('/crm/tasks/kpi-daily-summary', [KpiModuleController::class, 'crmTaskDailySummary'])->middleware('rop.branch.scope');
    Route::get('/crm/tasks/kpi-weekly-summary', [KpiModuleController::class, 'crmTaskWeeklySummary'])->middleware('rop.branch.scope');
    Route::post('/daily-reports', [DailyReportController::class, 'store']);
    Route::put('/daily-reports/{dailyReport}', [DailyReportController::class, 'update'])->middleware('rop.branch.scope');
    Route::patch('/daily-reports/{dailyReport}', [DailyReportController::class, 'update'])->middleware('rop.branch.scope');
    Route::post('/telegram/auth/link', [TelegramAuthController::class, 'link']);
    Route::post('/user/photo', [UserController::class, 'updateMyPhoto']);
    Route::delete('/user/photo', [UserController::class, 'deleteMyPhoto']);
    Route::post('/user/update-password', [UserController::class, 'updatePassword']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
    Route::put('/push-subscriptions', [PushSubscriptionController::class, 'store']);
    Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy']);
    Route::get('/audit/api-requests', [ApiRequestLogController::class, 'index']);
    Route::get('/audit/api-requests/{apiRequestLog}', [ApiRequestLogController::class, 'show'])->whereNumber('apiRequestLog');
    Route::get('/my/stories', [StoryController::class, 'myStories']);
    Route::post('/stories', [StoryController::class, 'store'])->middleware('throttle:30,60');
    Route::post('/stories/from-property/{property}', [StoryController::class, 'storeFromProperty'])->middleware('throttle:30,60');
    Route::post('/stories/from-reel/{reel}', [StoryController::class, 'storeFromReel'])->middleware('throttle:30,60');
    Route::patch('/stories/{story}', [StoryController::class, 'update'])->whereNumber('story');
    Route::delete('/stories/{story}', [StoryController::class, 'destroy'])->whereNumber('story');
    Route::patch('/stories/{story}/status', [StoryController::class, 'changeStatus'])->whereNumber('story');
    Route::get('/admin/stories', [AdminStoryController::class, 'index']);
    Route::patch('/admin/stories/{story}/status', [AdminStoryController::class, 'updateStatus'])->whereNumber('story');

    // Messaging
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::get('/conversations/unread-count', [ConversationController::class, 'unreadSummary']);
    Route::post('/conversations', [ConversationController::class, 'store']);
    Route::get('/conversations/available-users', [ConversationController::class, 'availableUsers']);
    Route::post('/conversations/direct', [ConversationController::class, 'storeDirect']);
    Route::get('/conversations/{conversation}', [ConversationController::class, 'show']);
    Route::get('/conversations/{conversation}/messages', [ConversationMessageController::class, 'index']);
    Route::post('/conversations/{conversation}/messages', [ConversationMessageController::class, 'store']);
    Route::post('/conversations/{conversation}/read', [ConversationMessageController::class, 'markRead']);
    Route::get('/conversations/{conversation}/participants', [ConversationParticipantController::class, 'index']);
    Route::post('/conversations/{conversation}/participants', [ConversationParticipantController::class, 'store']);
    Route::delete('/conversations/{conversation}/participants/{user}', [ConversationParticipantController::class, 'destroy']);
    Route::get('/support/conversations', [SupportConversationController::class, 'index']);
    Route::post('/support/conversations', [SupportConversationController::class, 'store']);
    Route::get('/support/conversations/{conversation}', [SupportConversationController::class, 'show']);
    Route::post('/chat/escalate', [SupportConversationController::class, 'store']);

    // Избранное
    Route::get('/favorites', [FavoriteController::class, 'index'])->middleware('rop.branch.scope');
    Route::get('/favorites/items', [\App\Http\Controllers\TypedFavoriteController::class, 'index']);
    Route::get('/favorites/keys', [\App\Http\Controllers\TypedFavoriteController::class, 'keys']);
    Route::get('new-buildings/{new_building}/reviews/mine', [\App\Http\Controllers\ResidentialReviewController::class, 'mine']);
    Route::post('new-buildings/{new_building}/reviews', [\App\Http\Controllers\ResidentialReviewController::class, 'store'])->middleware('throttle:10,1');
    Route::patch('new-buildings/{new_building}/reviews/{review}', [\App\Http\Controllers\ResidentialReviewController::class, 'update'])->whereNumber('review')->middleware('throttle:10,1');
    Route::post('new-buildings/{new_building}/reviews/{review}/complaints', [\App\Http\Controllers\ResidentialReviewController::class, 'complain'])->whereNumber('review')->middleware('throttle:10,1');
    Route::get('admin/new-buildings/{new_building}/reviews', [\App\Http\Controllers\ResidentialReviewController::class, 'adminIndex']);
    Route::get('admin/payment-programs', [\App\Http\Controllers\PaymentProgramController::class, 'adminIndex']);
    Route::get('admin/new-buildings/{new_building}/imports', [\App\Http\Controllers\ResidentialImportController::class, 'index']);
    Route::post('admin/new-buildings/{new_building}/imports/preview', [\App\Http\Controllers\ResidentialImportController::class, 'preview'])->middleware('throttle:10,1');
    Route::get('admin/new-buildings/{new_building}/imports/{batch}', [\App\Http\Controllers\ResidentialImportController::class, 'show'])->whereNumber('batch');
    Route::post('admin/new-buildings/{new_building}/imports/{batch}/apply', [\App\Http\Controllers\ResidentialImportController::class, 'apply'])->whereNumber('batch')->middleware('throttle:10,1');
    Route::get('admin/new-buildings/{new_building}/content', [\App\Http\Controllers\ResidentialContentController::class, 'adminIndex']);
    Route::post('admin/new-buildings/{new_building}/content/{kind}', [\App\Http\Controllers\ResidentialContentController::class, 'store'])->whereIn('kind', ['nearby-places', 'videos']);
    Route::patch('admin/new-buildings/{new_building}/content/{kind}/{record}', [\App\Http\Controllers\ResidentialContentController::class, 'update'])->whereIn('kind', ['nearby-places', 'videos'])->whereNumber('record');
    Route::delete('admin/new-buildings/{new_building}/content/{kind}/{record}', [\App\Http\Controllers\ResidentialContentController::class, 'destroy'])->whereIn('kind', ['nearby-places', 'videos'])->whereNumber('record');
    Route::post('admin/payment-programs', [\App\Http\Controllers\PaymentProgramController::class, 'store']);
    Route::patch('admin/payment-programs/{program}', [\App\Http\Controllers\PaymentProgramController::class, 'update'])->whereNumber('program');
    Route::get('admin/new-buildings/{new_building}/payment-programs', [\App\Http\Controllers\PaymentProgramController::class, 'adminIndex']);
    Route::post('admin/new-buildings/{new_building}/payment-programs', [\App\Http\Controllers\PaymentProgramController::class, 'store']);
    Route::patch('admin/new-buildings/{new_building}/payment-programs/{program}', [\App\Http\Controllers\PaymentProgramController::class, 'updateForBuilding'])->whereNumber('program');
    Route::patch('admin/new-buildings/{new_building}/reviews/{review}/moderation', [\App\Http\Controllers\ResidentialReviewController::class, 'moderate'])->whereNumber('review');
    Route::get('admin/new-buildings/{new_building}/review-complaints', [\App\Http\Controllers\ResidentialReviewController::class, 'complaints']);
    Route::patch('admin/new-buildings/{new_building}/review-complaints/{complaint}', [\App\Http\Controllers\ResidentialReviewController::class, 'resolve'])->whereNumber('complaint');
    Route::put('/favorites/items/{type}/{id}', [\App\Http\Controllers\TypedFavoriteController::class, 'store'])->whereIn('type', ['property', 'new_building', 'developer_unit'])->whereNumber('id');
    Route::delete('/favorites/items/{type}/{id}', [\App\Http\Controllers\TypedFavoriteController::class, 'destroy'])->whereIn('type', ['property', 'new_building', 'developer_unit'])->whereNumber('id');
    Route::post('/favorites/merge', [\App\Http\Controllers\TypedFavoriteController::class, 'merge'])->middleware('throttle:30,1');
    Route::post('/favorites', [FavoriteController::class, 'store'])->middleware('rop.branch.scope');
    Route::delete('/favorites/{property_id}', [FavoriteController::class, 'destroy'])->middleware('rop.branch.scope');

    Route::prefix('/crm/sms-campaigns')->controller(SmsCampaignController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/options', 'options');
        Route::post('/audience', 'audience')->name('sms-campaigns.audience');
        Route::post('/preview', 'preview');
        Route::post('/', 'store')->name('sms-campaigns.store');
        Route::get('/{id}/recipients', 'recipients')->whereNumber('id');
        Route::post('/{id}/cancel', 'cancel')->whereNumber('id');
        Route::get('/exclusions', 'exclusions');
        Route::post('/exclusions', 'exclude');
        Route::delete('/exclusions/{id}', 'include')->whereNumber('id');
    });

    Route::get('/bookings', [BookingController::class, 'index']);
    Route::get('/bookings/{id}/history', [BookingController::class, 'history'])->whereNumber('id');
    Route::get('/bookings/{id}', [BookingController::class, 'show'])->whereNumber('id');
    Route::middleware('non.client')->group(function () {
        Route::get('/marketing/property-contact-analytics', [\App\Http\Controllers\PropertyContactAnalyticsController::class, 'index']);
        Route::get('/my-properties', [PropertyController::class, 'myProperties']);
        Route::get('/properties/liquidity-feed', [PropertyLiquidityController::class, 'feed']);
        Route::get('/properties/top-50', [PropertyController::class, 'top50']);
        Route::get('/reports/properties/liquidity', [PropertyLiquidityController::class, 'report']);
        Route::get('/properties/{property}/liquidity/history', [PropertyLiquidityController::class, 'history'])->whereNumber('property');
        Route::post('/admin/properties/{property}/liquidity/recalculate', [PropertyLiquidityController::class, 'recalculate'])->whereNumber('property');
        Route::patch('/marketing/property-promotions/{property}', [PropertyLiquidityController::class, 'updatePromotion'])->whereNumber('property');
        Route::patch('/properties/{property}/liquidity/business-priority', [PropertyLiquidityController::class, 'updateBusinessPriority'])->whereNumber('property');

        // Properties CRUD + photos
        Route::post('/properties', [PropertyController::class, 'store'])->middleware('moderation.idempotent');
        Route::get('/properties/{property}/logs', [PropertyController::class, 'logs']);
        Route::post('/properties/{property}/detected-duplicates/{original}/confirm', [\App\Http\Controllers\PropertyModerationController::class, 'markDetectedDuplicate'])->whereNumber(['property', 'original'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/unit-clarification', [PropertyController::class, 'clarifyUnit'])->whereNumber('property')->middleware('throttle:30,1');
        Route::get('/properties/{property}/duplicate-status', [PropertyController::class, 'duplicateStatus'])->whereNumber('property');
        Route::get('/properties/{property}/duplicate-candidates', [PropertyController::class, 'duplicateCandidates']);
        Route::get('/properties/{property}/matching-clients', [PropertyController::class, 'matchingClients']);
        Route::put('/properties/{property}', [PropertyController::class, 'update'])->middleware('moderation.idempotent');
        Route::post('/properties/{property}/reopen', [\App\Http\Controllers\PropertyModerationController::class, 'reopen'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/refresh-listing-date', [PropertyController::class, 'refreshListingDate']);
        Route::patch('/properties/{property}/co-owner', [PropertyController::class, 'updateCoOwner'])->middleware('moderation.idempotent');
        Route::delete('/properties/{property}', [PropertyController::class, 'destroy']);
        Route::patch('/properties/{property}/moderation-listing', [PropertyController::class, 'updateModerationAndListingType']);
        Route::post('/properties/{property}/moderation/withdraw-changes', [\App\Http\Controllers\PropertyModerationController::class, 'withdrawChanges'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/moderation/submit', [\App\Http\Controllers\PropertyModerationController::class, 'submit'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/moderation/approve-all', [\App\Http\Controllers\PropertyModerationController::class, 'approveAll'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/moderation/withdraw-listing', [\App\Http\Controllers\PropertyModerationController::class, 'withdrawListing'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/withdraw', [\App\Http\Controllers\PropertyModerationController::class, 'withdrawListing'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/transfer', [\App\Http\Controllers\PropertyModerationController::class, 'transfer'])->middleware('moderation.idempotent')->middleware('moderation.payload:agent_id,co_owner_user_id');
        Route::post('/properties/{property}/moderation/cases/{case}/approve', [\App\Http\Controllers\PropertyModerationController::class, 'approveForProperty'])->whereNumber(['property', 'case'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/moderation/cases/{case}/reject', [\App\Http\Controllers\PropertyModerationController::class, 'rejectForProperty'])->whereNumber(['property', 'case'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/moderation/cases/{case}/withdraw', [\App\Http\Controllers\PropertyModerationController::class, 'withdrawCaseForProperty'])->whereNumber(['property', 'case'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/moderation/cases/{case}/appeal', [\App\Http\Controllers\PropertyModerationController::class, 'appealForProperty'])->whereNumber(['property', 'case'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/moderation/cases/{case}/resolve-appeal', [\App\Http\Controllers\PropertyModerationController::class, 'resolveAppeal'])->whereNumber(['property', 'case'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/duplicates/{candidate}/confirm', [\App\Http\Controllers\PropertyModerationController::class, 'confirmDuplicateForProperty'])->whereNumber(['property', 'candidate'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/duplicates/{candidate}/dismiss', [\App\Http\Controllers\PropertyModerationController::class, 'dismissDuplicateForProperty'])->whereNumber(['property', 'candidate'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/duplicates/{candidate}/merge', [\App\Http\Controllers\PropertyModerationController::class, 'mergeDuplicateForProperty'])->whereNumber(['property', 'candidate'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/duplicates/{candidate}/reject', [\App\Http\Controllers\PropertyModerationController::class, 'rejectDuplicateForProperty'])->whereNumber(['property', 'candidate'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::get('/property-moderation-cases', [\App\Http\Controllers\PropertyModerationController::class, 'queue']);
        Route::post('/property-moderation-cases/{case}/approve', [\App\Http\Controllers\PropertyModerationController::class, 'approve'])->whereNumber('case')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-moderation-cases/{case}/reject', [\App\Http\Controllers\PropertyModerationController::class, 'reject'])->whereNumber('case')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-moderation-cases/{case}/break-glass-approve', [\App\Http\Controllers\PropertyModerationController::class, 'breakGlassApprove'])->whereNumber('case')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-moderation-cases/{case}/appeal', [\App\Http\Controllers\PropertyModerationController::class, 'appeal'])->whereNumber('case')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-moderation-cases/{case}/withdraw', [\App\Http\Controllers\PropertyModerationController::class, 'withdrawCase'])->whereNumber('case')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-duplicate-candidates/{candidate}/decision', [\App\Http\Controllers\PropertyModerationController::class, 'decideDuplicate'])->whereNumber('candidate')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-duplicate-candidates/{candidate}/escalate', [\App\Http\Controllers\PropertyModerationController::class, 'escalateDuplicate'])->whereNumber('candidate')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-duplicate-candidates/{candidate}/merge', [\App\Http\Controllers\PropertyModerationController::class, 'mergeDuplicate'])->whereNumber('candidate')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/promotion-settings', [\App\Http\Controllers\PropertyModerationController::class, 'setPromotion'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/promotions', [\App\Http\Controllers\PropertyModerationController::class, 'requestPromotion'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/promotions/{promotion}/approve', [\App\Http\Controllers\PropertyModerationController::class, 'approvePromotionForProperty'])->whereNumber(['property', 'promotion'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/promotions/{promotion}/reject', [\App\Http\Controllers\PropertyModerationController::class, 'rejectPromotionForProperty'])->whereNumber(['property', 'promotion'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/properties/{property}/promotions/{promotion}/revoke', [\App\Http\Controllers\PropertyModerationController::class, 'revokePromotionForProperty'])->whereNumber(['property', 'promotion'])->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::get('/property-promotions', [\App\Http\Controllers\PropertyModerationController::class, 'promotionQueue']);
        Route::get('/employee-trust', [\App\Http\Controllers\PropertyModerationController::class, 'trustReport']);
        Route::post('/property-promotions/{promotion}/approve', [\App\Http\Controllers\PropertyModerationController::class, 'approvePromotion'])->whereNumber('promotion')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-promotions/{promotion}/reject', [\App\Http\Controllers\PropertyModerationController::class, 'rejectPromotion'])->whereNumber('promotion')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('/property-promotions/{promotion}/revoke', [\App\Http\Controllers\PropertyModerationController::class, 'revokePromotion'])->whereNumber('promotion')->middleware('moderation.idempotent')->middleware('moderation.payload');
        Route::post('properties/{property}/photos', [PropertyPhotoController::class, 'store'])->middleware('moderation.idempotent');
        Route::put('properties/{property}/photos/reorder', [PropertyPhotoController::class, 'reorder'])->middleware('moderation.idempotent');
        Route::delete('properties/{property}/photos/{photo}', [PropertyPhotoController::class, 'destroy'])->whereNumber('photo')->middleware('moderation.idempotent');
        Route::post('/reels/direct-upload', [ReelController::class, 'initDirectUpload'])->middleware('rop.branch.scope');
        Route::post('/reels/{reel}/complete-upload', [ReelController::class, 'completeDirectUpload'])->middleware('rop.branch.scope');
        Route::post('/reels', [ReelController::class, 'store'])->middleware('rop.branch.scope');
        Route::put('/reels/{reel}', [ReelController::class, 'update'])->middleware('rop.branch.scope');
        Route::patch('/reels/{reel}', [ReelController::class, 'update'])->middleware('rop.branch.scope');
        Route::patch('/reels/{reel}/publish', [ReelController::class, 'publish'])->middleware('rop.branch.scope');
        Route::delete('/reels/{reel}', [ReelController::class, 'destroy'])->middleware('rop.branch.scope');

        // Справочники (админ)
        Route::apiResource('property-types', PropertyTypeController::class)->except(['index']);
        Route::apiResource('property-statuses', PropertyStatusController::class)->except(['index']);
        Route::apiResource('locations', LocationController::class)->except(['index']);
        Route::apiResource('building-types', BuildingTypeController::class)->except(['index']);
        Route::apiResource('parking-types', ParkingTypeController::class)->except(['index']);
        Route::apiResource('heating-types', HeatingTypeController::class)->except(['index']);
        Route::apiResource('contract-types', ContractTypeController::class)->except(['index']);
        Route::apiResource('document-types', DocumentTypeController::class)->except(['index']);
        Route::apiResource('repair-types', RepairTypeController::class)->except(['index']);
        Route::apiResource('branches', BranchController::class)->except(['index']);
        Route::post('branch-groups/{branchGroup}/merge-preview', [BranchGroupController::class, 'mergePreview'])->middleware('rop.branch.scope');
        Route::post('branch-groups/{branchGroup}/merge', [BranchGroupController::class, 'merge'])->middleware('rop.branch.scope');
        Route::apiResource('branch-groups', BranchGroupController::class)->middleware('rop.branch.scope');
        Route::apiResource('developers', DeveloperController::class)->except(['index', 'show']);
        Route::apiResource('features', FeatureController::class)->except(['index', 'show']);
        Route::apiResource('tags', TagController::class)->except(['index', 'show']);
        Route::apiResource('materials', MaterialController::class)->except(['index', 'show']);
        Route::apiResource('construction-stages', ConstructionStageController::class)->except(['index', 'show']);

        Route::apiResource('roles', RoleController::class);
        Route::controller(\App\Http\Controllers\ClientRecruitmentController::class)->middleware('throttle:30,1,client-recruitment')->group(function () {
            Route::post('/user/client-recruitment/lookup', 'lookup');
            Route::post('/user/{clientId}/recruit-agent', 'store')->whereNumber('clientId');
        });
        Route::post('/user/{user}/photo', [UserController::class, 'updatePhoto']);
        Route::get('/user/{user}/dismissal-preview', [UserController::class, 'dismissalPreview']);
        Route::get('/user/{user}/restoration-preview', [UserController::class, 'restorationPreview']);
        Route::post('/user/{user}/restore', [UserController::class, 'restore']);
        Route::get('/user/{user}/audit-logs', [UserController::class, 'auditLogs']);
        Route::apiResource('user', UserController::class);
        Route::get('/clients/settings', [ClientController::class, 'settings']);
        Route::put('/clients/settings', [ClientController::class, 'updateSettings']);
        Route::patch('/clients/settings', [ClientController::class, 'updateSettings']);
        Route::get('/deal-pipelines/{dealPipeline}/board', [DealPipelineController::class, 'board'])->middleware('rop.branch.scope');
        Route::patch('/deal-pipelines/{dealPipeline}/stages/reorder', [DealStageController::class, 'reorder']);
        Route::post('/deal-pipelines/{dealPipeline}/stages', [DealStageController::class, 'store']);
        Route::apiResource('deal-pipelines', DealPipelineController::class)->middleware('rop.branch.scope');
        Route::apiResource('deal-stages', DealStageController::class)->only(['show', 'update', 'destroy']);
        Route::patch('/deals/{deal}/move', [DealController::class, 'move'])->middleware('rop.branch.scope');
        Route::post('/deals/{deal}/claim', [DealController::class, 'claim']);
        Route::apiResource('deals', DealController::class)->middleware('rop.branch.scope');
        Route::get('/crm/owner-calls', [\App\Http\Controllers\OwnerCallController::class, 'index'])->middleware('rop.branch.scope');
        Route::get('/crm/owner-calls/statistics', [\App\Http\Controllers\OwnerCallController::class, 'statistics'])->middleware('rop.branch.scope');
        Route::get('/crm/owner-calls/{property}/history', [\App\Http\Controllers\OwnerCallController::class, 'history'])->middleware('rop.branch.scope');
        Route::post('/crm/owner-calls/{property}', [\App\Http\Controllers\OwnerCallController::class, 'store'])->middleware('rop.branch.scope');
        Route::get('/crm/property-control/report', [PropertyControlReportController::class, 'summary']);
        Route::get('/crm/property-control/export', [PropertyControlReportController::class, 'export']);
        Route::get('/crm/property-control/meta', [PropertyControlReportController::class, 'meta']);
        Route::get('/crm/marketing-leads', [\App\Http\Controllers\MarketingLeadReportController::class, 'index'])->middleware('rop.branch.scope');
        Route::post('/crm/marketing-leads/{lead}/sales/{property}/review', [\App\Http\Controllers\MarketingLeadReportController::class, 'review'])->middleware('rop.branch.scope');
        Route::post('/crm/marketing-leads/{lead}/classification', [\App\Http\Controllers\MarketingLeadReportController::class, 'classify'])->middleware('rop.branch.scope');
        Route::post('/leads/{lead}/convert', [LeadController::class, 'convert'])->middleware('rop.branch.scope');
        Route::apiResource('leads', LeadController::class)->middleware('rop.branch.scope');
        Route::get('/crm/leads/{lead}/activities', [CrmActivityController::class, 'leadIndex'])->middleware('rop.branch.scope');
        Route::post('/crm/leads/{lead}/activities', [CrmActivityController::class, 'leadStore'])->middleware('rop.branch.scope');
        Route::get('/crm/deals/{deal}/activities', [CrmActivityController::class, 'dealIndex'])->middleware('rop.branch.scope');
        Route::post('/crm/deals/{deal}/activities', [CrmActivityController::class, 'dealStore'])->middleware('rop.branch.scope');
        Route::get('/crm/reports/performance', [CrmReportController::class, 'performance'])->middleware('rop.branch.scope');
        Route::post('/clients/duplicate-check', [ClientController::class, 'duplicateCheck']);
        Route::post('/clients/restore', [ClientController::class, 'restore']);
        Route::post('/clients/attach-existing', [ClientController::class, 'attachExisting']);
        Route::get('/clients/{client}/activities', [ClientController::class, 'activities']);
        Route::get('/clients/{client}/matching-properties', [ClientController::class, 'matchingProperties']);
        Route::get('/clients/{client}/collaborators', [ClientController::class, 'collaborators']);
        Route::post('/clients/{client}/collaborators', [ClientController::class, 'storeCollaborator']);
        Route::delete('/clients/{client}/collaborators/{user}', [ClientController::class, 'destroyCollaborator']);
        Route::apiResource('clients', ClientController::class);
        Route::apiResource('clients.needs', ClientNeedController::class)->only(['index', 'store']);
        Route::apiResource('client-needs', ClientNeedController::class)->only(['show', 'update', 'destroy']);
        Route::apiResource('client-types', ClientTypeController::class)->except(['index']);
        Route::apiResource('client-need-types', ClientNeedTypeController::class)->except(['index']);
        Route::apiResource('client-need-statuses', ClientNeedStatusController::class)->except(['index']);

        // Показы
        Route::post('/bookings', [BookingController::class, 'store']);
        Route::put('/bookings/{id}', [BookingController::class, 'update']);
        Route::patch('/bookings/{id}/result', [BookingController::class, 'result'])->whereNumber('id');
        Route::patch('/bookings/{id}/reschedule', [BookingController::class, 'reschedule'])->whereNumber('id');
        Route::patch('/bookings/{id}', [BookingController::class, 'update']);
        Route::get('/bookings/agents-report', [BookingController::class, 'agentsReport']);

        Route::get('/properties/{property}/advertising-payments', [\App\Http\Controllers\AdvertisingPaymentController::class, 'index'])->whereNumber('property');
        Route::post('/properties/{id}/advertising-payments', [\App\Http\Controllers\AdvertisingPaymentController::class, 'store'])->whereNumber('id');
        Route::post('/properties/{id}/advertising-payments/{payment}/void', [\App\Http\Controllers\AdvertisingPaymentController::class, 'voidPayment'])->whereNumber(['id','payment']);
        Route::post('/properties/{id}/rental-commission', [\App\Http\Controllers\SaleSplitController::class, 'completeRental'])->whereNumber('id');
        Route::post('/properties/{id}/sale-split', [\App\Http\Controllers\SaleSplitController::class, 'store'])->whereNumber('id');
        Route::get('/properties/{id}/deposit-custody', [\App\Http\Controllers\PropertyDepositCustodyController::class, 'show'])->whereNumber('id');
        Route::post('/properties/{id}/deposit-custody', [\App\Http\Controllers\PropertyDepositCustodyController::class, 'store'])->whereNumber('id');
        Route::get('/properties/{id}/legal', [\App\Http\Controllers\PropertyLegalController::class, 'show'])->whereNumber('id');
        Route::patch('/properties/{id}/legal', [\App\Http\Controllers\PropertyLegalController::class, 'update'])->whereNumber('id');

        // Отчёты
        Route::get('/reports/advertising', [\App\Http\Controllers\AdvertisingPaymentController::class, 'report']);
        Route::get('/reports/properties/cancelled-deposits/{id}/refunds', [\App\Http\Controllers\CancelledDepositRefundController::class, 'show'])->whereNumber('id');
        Route::post('/reports/properties/cancelled-deposits/{id}/refunds', [\App\Http\Controllers\CancelledDepositRefundController::class, 'store'])->whereNumber('id');
        Route::get('/reports/properties/cancelled-deposits', [PropertyReportController::class, 'cancelledDeposits']);
        Route::get('/reports/properties/group-sales', [PropertyReportController::class, 'groupSales']);
        Route::get('/reports/properties/status-inventory', [PropertyReportController::class, 'statusInventory']);
        // --- Агентские отчёты (дополнительно) ---
        Route::middleware('rop.branch.scope')->group(function () {
            Route::get('/reports/employees', [PropertyReportController::class, 'employees']);
            Route::get('/reports/agent/contracts', [PropertyReportController::class, 'agentContractsStats']);
            Route::get('/reports/agent/clients', [PropertyReportController::class, 'agentClientsStats']);
            Route::get('/reports/agent/shows', [PropertyReportController::class, 'agentShowsStats']);
            Route::get('/reports/agent/earnings', [PropertyReportController::class, 'agentEarningsReport']);
            Route::get('/reports/properties/summary', [PropertyReportController::class, 'summary']);
            Route::get('/reports/properties/manager-efficiency', [PropertyReportController::class, 'managerEfficiency']);
            Route::get('/reports/properties/by-status', [PropertyReportController::class, 'byStatus']);
            Route::get('/reports/properties/by-type', [PropertyReportController::class, 'byType']);
            Route::get('/reports/properties/by-location', [PropertyReportController::class, 'byLocation']);
            Route::get('/reports/properties/monthly-comparison', [PropertyReportController::class, 'monthlyComparison']);
            Route::get('/reports/properties/monthly-comparison-range', [PropertyReportController::class, 'monthlyComparisonRange']);
            Route::get('/reports/properties/time-series', [PropertyReportController::class, 'timeSeries']);
            Route::get('/reports/properties/price-buckets', [PropertyReportController::class, 'priceBuckets']);
            Route::get('/reports/properties/rooms-hist', [PropertyReportController::class, 'roomsHistogram']);
            Route::get('/reports/properties/agents-leaderboard', [PropertyReportController::class, 'agentsLeaderboard']);
            Route::get('/reports/properties/conversion', [PropertyReportController::class, 'conversionFunnel']);
            Route::get('/reports/missing-phone/agents-by-status', [PropertyReportController::class, 'missingPhoneAgentsByStatus']);
            Route::get('/reports/missing-phone/list', [PropertyReportController::class, 'missingPhoneList']);
            // детализированный (по одному агенту) — уже есть
            Route::get('/reports/agents/{agent}/properties', [PropertyReportController::class, 'agentPropertiesReport']);
        });

        Route::get('/properties/{property}/deposit-agents', [PropertyController::class, 'depositAgents']);

        Route::post(
            '/properties/{property}/deal',
            [PropertyController::class, 'saveDeal']
        )->middleware('moderation.idempotent');

        // агрегированный — новый (без параметра agent)
        Route::get('/reports/agents/properties', [PropertyReportController::class, 'agentPropertiesReport'])->middleware('rop.branch.scope');

        // Новостройки (админ) + полностью ВЛОЖЕННЫЕ blocks/units c CRUD
        Route::apiResource('new-buildings', NewBuildingController::class)->except(['index', 'show']);
        Route::get('admin/new-buildings', [NewBuildingController::class, 'adminIndex']);
        Route::get('admin/new-buildings/{new_building}', [NewBuildingController::class, 'adminShow']);
        Route::get('admin/new-buildings/{new_building}/unit-generations', [\App\Http\Controllers\ResidentialGenerationController::class, 'index']);
        Route::post('admin/new-buildings/{new_building}/unit-generations/preview', [\App\Http\Controllers\ResidentialGenerationController::class, 'preview'])->middleware('throttle:10,1');
        Route::get('admin/new-buildings/{new_building}/unit-generations/{batch}', [\App\Http\Controllers\ResidentialGenerationController::class, 'show']);
        Route::post('admin/new-buildings/{new_building}/unit-generations/{batch}/apply', [\App\Http\Controllers\ResidentialGenerationController::class, 'apply'])->middleware('throttle:10,1');
        Route::get('admin/new-buildings/{new_building}/floor-templates', [\App\Http\Controllers\ResidentialGenerationController::class, 'templates']);
        Route::get('admin/new-buildings/{new_building}/floor-templates/{template}', [\App\Http\Controllers\ResidentialGenerationController::class, 'template']);
        Route::post('admin/new-buildings/{new_building}/floor-templates', [\App\Http\Controllers\ResidentialGenerationController::class, 'saveTemplate']);
        Route::patch('admin/new-buildings/{new_building}/floor-templates/{template}', [\App\Http\Controllers\ResidentialGenerationController::class, 'saveTemplate']);
        Route::delete('admin/new-buildings/{new_building}/floor-templates/{template}', [\App\Http\Controllers\ResidentialGenerationController::class, 'deleteTemplate']);
        Route::post('admin/new-building-drafts', [\App\Http\Controllers\ResidentialEditorController::class, 'draft']);
        Route::get('admin/new-buildings/{new_building}/availability-grid', [\App\Http\Controllers\ResidentialEditorController::class, 'grid']);
        Route::get('admin/new-buildings/{new_building}/readiness', [\App\Http\Controllers\ResidentialEditorController::class, 'readiness']);
        Route::post('admin/new-buildings/{new_building}/submit-review', [\App\Http\Controllers\ResidentialEditorController::class, 'submit']);
        Route::get('admin/new-buildings/{new_building}/consultants', [NewBuildingController::class, 'consultants']);
        Route::get('admin/new-buildings/{new_building}/units', [DeveloperUnitController::class, 'adminIndex']);
        Route::get('admin/new-buildings/{new_building}/units/{unit}', [DeveloperUnitController::class, 'adminShow']);
        Route::get('admin/new-buildings/{new_building}/{kind}', [\App\Http\Controllers\ResidentialStructureController::class, 'index'])->whereIn('kind', ['entrances', 'layouts', 'floor-plans']);
        Route::get('admin/new-buildings/{new_building}/{kind}/{record}/usage', [\App\Http\Controllers\ResidentialStructureController::class, 'usage'])->whereIn('kind', ['entrances', 'layouts', 'floor-plans']);
        Route::post('admin/new-buildings/{new_building}/{kind}', [\App\Http\Controllers\ResidentialStructureController::class, 'store'])->whereIn('kind', ['entrances', 'layouts', 'floor-plans']);
        Route::patch('admin/new-buildings/{new_building}/{kind}/{record}', [\App\Http\Controllers\ResidentialStructureController::class, 'update'])->whereIn('kind', ['entrances', 'layouts', 'floor-plans']);
        Route::delete('admin/new-buildings/{new_building}/{kind}/{record}', [\App\Http\Controllers\ResidentialStructureController::class, 'destroy'])->whereIn('kind', ['entrances', 'layouts', 'floor-plans']);
        Route::post('admin/new-buildings/{new_building}/{kind}/{record}/image', [\App\Http\Controllers\ResidentialStructureController::class, 'image'])->whereIn('kind', ['layouts', 'floor-plans']);
        Route::post('admin/new-buildings/{new_building}/floor-plans/{record}/exception', [\App\Http\Controllers\ResidentialStructureController::class, 'exception'])->whereNumber('record');
        Route::patch('admin/new-buildings/{new_building}/masterplan/{photo}/regions', [\App\Http\Controllers\ResidentialPlanController::class, 'regions'])->whereNumber('photo');

        Route::scopeBindings()->middleware(\App\Http\Middleware\ResidentialResourceAccess::class)->group(function () {
            Route::apiResource('new-buildings.blocks', NewBuildingBlockController::class)->except(['index', 'show']);
            Route::apiResource('new-buildings.units', DeveloperUnitController::class)->except(['index', 'show']);

            // ФОТО новостройки — полностью вложенные
            Route::post('new-buildings/{new_building}/photos', [NewBuildingPhotoController::class, 'store']);
            Route::patch('new-buildings/{new_building}/photos/{photo}', [NewBuildingPhotoController::class, 'update']);
            Route::delete('new-buildings/{new_building}/photos/{photo}', [NewBuildingPhotoController::class, 'destroy']);
            Route::post('new-buildings/{new_building}/photos/{photo}/cover', [NewBuildingPhotoController::class, 'setCover']);
            Route::put('new-buildings/{new_building}/photos/reorder', [NewBuildingPhotoController::class, 'reorder']);

            // ФОТО юнита — полностью вложенные
            Route::get('admin/new-buildings/{new_building}/photos', [NewBuildingPhotoController::class, 'index']);
            Route::get('admin/new-buildings/{new_building}/blocks', [NewBuildingBlockController::class, 'index']);
            Route::get('admin/new-buildings/{new_building}/blocks/{block}', [NewBuildingBlockController::class, 'show']);
            Route::get('admin/new-buildings/{new_building}/units/{unit}/photos', [DeveloperUnitPhotoController::class, 'index']);
            Route::post('new-buildings/{new_building}/units/{unit}/photos', [DeveloperUnitPhotoController::class, 'store']);
            Route::patch('new-buildings/{new_building}/units/{unit}/photos/{photo}', [DeveloperUnitPhotoController::class, 'update']);
            Route::delete('new-buildings/{new_building}/units/{unit}/photos/{photo}', [DeveloperUnitPhotoController::class, 'destroy']);
            Route::put('new-buildings/{new_building}/units/{unit}/photos/reorder', [DeveloperUnitPhotoController::class, 'reorder']);
            Route::post('new-buildings/{new_building}/units/{unit}/photos/{photo}/cover', [DeveloperUnitPhotoController::class, 'setCover']);

            // A new relation selects a global catalog item, not an already attached feature.
            Route::post('new-buildings/{new_building}/features/{feature}', [NewBuildingController::class, 'attachFeature'])->withoutScopedBindings();
            Route::delete('new-buildings/{new_building}/features/{feature}', [NewBuildingController::class, 'detachFeature']);
        });

        // Подборки внутренней CRM Aura.
        Route::get('/selections', [SelectionController::class, 'index'])->middleware('rop.branch.scope');
        Route::post('/selections', [SelectionController::class, 'store'])->middleware('rop.branch.scope');
        Route::get('/selections/{id}', [SelectionController::class, 'show'])->middleware('rop.branch.scope');
    });
});

// --- CHAT (вне sanctum для бота/вебхуков) ---
Route::middleware(['api'])->group(function () {
    Route::post('/chat', [ChatController::class, 'handle']);
    Route::post('/chat/feedback', [ChatController::class, 'feedback'])->middleware(['auth:sanctum', 'active.user']);
    Route::post('/telegram/webhook', [TelegramAuthController::class, 'webhook']);
});

// --- Публичная подборка по hash ---
Route::get('/selections/public/{hash}', [SelectionController::class, 'publicShow']);

Route::post('/selections/public/{hash}/events', [SelectionController::class, 'publicEvent'])->middleware('throttle:30,1');
