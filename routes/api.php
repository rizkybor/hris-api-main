<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AnalyticsSourceController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AnnualArchiveController;
use App\Http\Controllers\AssetMaintenanceLogController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceSettingController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BankAccountController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\CertificateSettingController;
use App\Http\Controllers\CertificateTemplateController;
use App\Http\Controllers\ClientAttachmentController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientEvaluationController;
use App\Http\Controllers\ClientTaskListController;
use App\Http\Controllers\ClientTaskPaymentController;
use App\Http\Controllers\ClientTaskPivotController;
use App\Http\Controllers\ClientTaskScopeController;
use App\Http\Controllers\CompanyAboutController;
use App\Http\Controllers\CompanyAssetController;
use App\Http\Controllers\CompanyCashTransactionController;
use App\Http\Controllers\CompanyFinanceController;
use App\Http\Controllers\ConfigurableOptionController;
use App\Http\Controllers\CredentialAccountController;
use App\Http\Controllers\CrmActivityController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardInsightsController;
use App\Http\Controllers\DashboardWidgetController;
use App\Http\Controllers\DivisionCodeController;
use App\Http\Controllers\DocumentLetterController;
use App\Http\Controllers\DocumentSettingController;
use App\Http\Controllers\DocumentSummaryController;
use App\Http\Controllers\EmployeeFileController;
use App\Http\Controllers\EmployeeProfileController;
use App\Http\Controllers\EmployeeResignationController;
use App\Http\Controllers\FilesCompanyController;
use App\Http\Controllers\FixedCostController;
use App\Http\Controllers\FlowchartController;
use App\Http\Controllers\GreetingController;
use App\Http\Controllers\HolidayController;
use App\Http\Controllers\InfrastructureToolController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LandingPageRateSettingController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LeadSearchController;
use App\Http\Controllers\LeadSettingController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\LetterCodeController;
use App\Http\Controllers\LetterController;
use App\Http\Controllers\LicenseCertificateController;
use App\Http\Controllers\LicenseController;
use App\Http\Controllers\LicenseInstallController;
use App\Http\Controllers\LicenseInstallLinkController;
use App\Http\Controllers\LicenseProductController;
use App\Http\Controllers\LicensePublicController;
use App\Http\Controllers\LicenseReleaseController;
use App\Http\Controllers\MaintenanceContractController;
use App\Http\Controllers\MaintenanceWorkController;
use App\Http\Controllers\MeetingNoteCommentController;
use App\Http\Controllers\MeetingNoteController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OptionController;
use App\Http\Controllers\PaymentReceiptController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PayrollSettingController;
use App\Http\Controllers\PayslipController;
use App\Http\Controllers\PerformanceReviewController;
use App\Http\Controllers\ProjectBillingController;
use App\Http\Controllers\ProjectCalculationController;
use App\Http\Controllers\ProjectCashTransactionController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectDocumentController;
use App\Http\Controllers\ProjectProgressExportController;
use App\Http\Controllers\ProjectRateSettingController;
use App\Http\Controllers\ProjectTaskCommentController;
use App\Http\Controllers\ProjectTaskController;
use App\Http\Controllers\ProjectUatController;
use App\Http\Controllers\ProposalController;
use App\Http\Controllers\PublicInstagramController;
use App\Http\Controllers\PublicScreeningController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\RegionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\ScreeningController;
use App\Http\Controllers\SdmFieldController;
use App\Http\Controllers\SdmResourceController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ServerAgentController;
use App\Http\Controllers\ServerMonitorController;
use App\Http\Controllers\ServiceCatalogController;
use App\Http\Controllers\SocialImportController;
use App\Http\Controllers\SocialPostController;
use App\Http\Controllers\SocialSettingController;
use App\Http\Controllers\StaffPermissionController;
use App\Http\Controllers\StaffTaskCommentController;
use App\Http\Controllers\StaffTaskController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TeamController;
use Illuminate\Support\Facades\Route;

// License Manager public activation API (no user session in the apps).
// Lives outside v1 because the paths are compiled into the apps.
// {product} is the product code (e.g. occa).
Route::prefix('licenses/{product}')
    ->where(['product' => '[a-z0-9]+(?:-[a-z0-9]+)*'])
    ->middleware('throttle:20,1')
    ->group(function () {
        Route::post('activate', [LicensePublicController::class, 'activate']);
        Route::post('refresh', [LicensePublicController::class, 'refresh']);
        Route::post('deactivate', [LicensePublicController::class, 'deactivate']);
        // After a reinstall: the existing activation of this device id (never a new seat).
        Route::post('restore', [LicensePublicController::class, 'restore']);
        // Move an activation to the device's new id (seat and per-device key move along).
        Route::post('rebind', [LicensePublicController::class, 'rebind']);
        // Version list and update check (no device or key needed for the list).
        Route::get('releases', [LicensePublicController::class, 'releases']);
        Route::get('releases/latest', [LicensePublicController::class, 'latestRelease']);
        // The installer of a published version, for a license key that covers it.
        Route::get('releases/{version}/download', [LicensePublicController::class, 'download'])->where('version', '[0-9]+\.[0-9]+\.[0-9]+');
    });

// Over-the-air iPad install through a single-use link (no login, the token
// is the credential): an HTML page with the Install button, the iOS OTA
// manifest and the .ipa. The link is used once the .ipa streamed completely.
Route::prefix('licenses/{product}/install/{token}')
    ->where(['product' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'token' => '[A-Za-z0-9]{20,80}'])
    ->middleware('throttle:30,1')
    ->group(function () {
        Route::get('/', [LicenseInstallController::class, 'page']);
        Route::get('manifest.plist', [LicenseInstallController::class, 'manifest']);
        Route::get('app.ipa', [LicenseInstallController::class, 'ipa']);
    });

// The path the OCCA app already uses: alias for product "occa".
Route::prefix('occa/license')
    ->middleware('throttle:20,1')
    ->group(function () {
        Route::post('activate', [LicensePublicController::class, 'activate'])->defaults('product', 'occa');
        Route::post('refresh', [LicensePublicController::class, 'refresh'])->defaults('product', 'occa');
        Route::post('deactivate', [LicensePublicController::class, 'deactivate'])->defaults('product', 'occa');
        Route::post('restore', [LicensePublicController::class, 'restore'])->defaults('product', 'occa');
        Route::post('rebind', [LicensePublicController::class, 'rebind'])->defaults('product', 'occa');
    });

Route::prefix('v1')
    ->group(function () {

        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-reset');
        Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');

        // HRIS server agent (runs on each monitored VPS; authenticates with
        // its own per-server token, not a user session).
        Route::get('server-agent/install.sh', [ServerAgentController::class, 'installScript'])->middleware('throttle:30,1')->name('server-agent.install');
        Route::get('server-agent/agent.py', [ServerAgentController::class, 'agentScript'])->middleware('throttle:30,1')->name('server-agent.script');
        Route::post('server-agent/report', [ServerAgentController::class, 'report'])->middleware('throttle:60,1')->name('server-agent.report');

        // Client Screening form on the company website (no login; never
        // returns prices) -- open form, or an invite link by token.
        Route::get('public/screening/form', [PublicScreeningController::class, 'form'])->middleware('throttle:60,1');
        Route::post('public/screening', [PublicScreeningController::class, 'store'])->middleware('throttle:screening-submit');
        Route::put('public/screening/{token}', [PublicScreeningController::class, 'update'])->middleware('throttle:60,1');

        // Latest Instagram posts for the company website (cached, no login).
        Route::get('public/instagram/latest', [PublicInstagramController::class, 'latest'])->middleware('throttle:60,1');
        Route::get('public/instagram/{id}/image', [PublicInstagramController::class, 'image'])
            ->where('id', '[0-9]+')->middleware('throttle:240,1')->name('public.instagram.image');

        Route::middleware('auth:sanctum')->group(function () {
            Route::get('me', [AuthController::class, 'me']);
            Route::put('me', [AuthController::class, 'updateProfile']);

            Route::post('logout', [AuthController::class, 'logout']);

            Route::get('teams/statistics', [TeamController::class, 'getStatistics']);
            Route::get('teams/org-chart', [TeamController::class, 'getOrgChart']);
            Route::get('teams/all/paginated', [TeamController::class, 'getAllPaginated']);
            Route::get('teams/{team}/statistics', [TeamController::class, 'getTeamStatistics']);
            Route::get('teams/{team}/chart-data', [TeamController::class, 'getTeamChartData']);
            Route::post('teams/{team}/add-member', [TeamController::class, 'addMember']);
            Route::post('teams/{team}/remove-member', [TeamController::class, 'removeMember']);
            Route::apiResource('teams', TeamController::class);

            Route::get('my-profile', [EmployeeProfileController::class, 'getMyProfile']);
            Route::get('my-profile/id-card', [EmployeeProfileController::class, 'downloadIdCard']);
            Route::get('my-team', [EmployeeProfileController::class, 'getMyTeam']);
            Route::get('my-team/members', [EmployeeProfileController::class, 'getMyTeamMembers']);
            Route::get('my-team/projects', [EmployeeProfileController::class, 'getMyTeamProjects']);
            Route::get('employees/statistics', [EmployeeProfileController::class, 'getStatistics']);
            Route::get('employees/contract-alerts', [EmployeeProfileController::class, 'getContractAlerts']);
            Route::get('employees/{id}/performance-statistics', [EmployeeProfileController::class, 'getPerformanceStatistics']);
            Route::post('employees/{id}/toggle-account-status', [EmployeeProfileController::class, 'toggleAccountStatus']);
            Route::get('employees/all/paginated', [EmployeeProfileController::class, 'getAllPaginated']);
            Route::get('employees/deleted', [EmployeeProfileController::class, 'deleted']);
            Route::get('employees/{id}/raport-reviews', [EmployeeProfileController::class, 'raportReviews']);
            Route::post('employees/{id}/restore', [EmployeeProfileController::class, 'restore']);
            Route::apiResource('employees', EmployeeProfileController::class);

            Route::get('employees/{employeeId}/files', [EmployeeFileController::class, 'index']);
            Route::post('employees/{employeeId}/files', [EmployeeFileController::class, 'store']);
            Route::delete('employee-files/{id}', [EmployeeFileController::class, 'destroy']);

            Route::get('projects/statistics', [ProjectController::class, 'getStatistics']);
            Route::get('projects/all/paginated', [ProjectController::class, 'getAllPaginated']);
            Route::get('projects/{id}/export-progress', [ProjectController::class, 'exportProgress']);
            // Progress report with an optional cover letter (Surat Pengantar), one PDF
            Route::get('projects/{id}/cover-letter-options', [ProjectProgressExportController::class, 'options']);
            Route::post('projects/{id}/export-progress', [ProjectProgressExportController::class, 'export']);
            Route::apiResource('projects', ProjectController::class);

            Route::apiResource('project-tasks', ProjectTaskController::class);
            Route::get('project-tasks/all/paginated', [ProjectTaskController::class, 'getAllPaginated']);
            Route::get('my-tasks', [ProjectTaskController::class, 'getMyTasks']);

            Route::get('project-tasks/{taskId}/comments', [ProjectTaskCommentController::class, 'index']);
            Route::post('project-tasks/{taskId}/comments', [ProjectTaskCommentController::class, 'store']);
            Route::delete('project-task-comments/{id}', [ProjectTaskCommentController::class, 'destroy']);

            // Project Documents
            Route::apiResource('project-documents', ProjectDocumentController::class);

            // UAT rounds agreed with the client and each round held
            Route::get('projects/{projectId}/uat', [ProjectUatController::class, 'index']);
            Route::get('projects/{projectId}/uat/sessions/{sessionId}/export-options', [ProjectUatController::class, 'exportOptions']);
            Route::get('projects/{projectId}/uat/sessions/{sessionId}/berita-acara/options', [ProjectUatController::class, 'beritaAcaraOptions']);
            Route::post('projects/{projectId}/uat/sessions/{sessionId}/berita-acara', [ProjectUatController::class, 'generateBeritaAcara']);
            Route::get('projects/{projectId}/uat/sessions/{sessionId}/berita-acara', [ProjectUatController::class, 'beritaAcaraPdf']);
            Route::post('projects/{projectId}/uat/sessions/{sessionId}/export', [ProjectUatController::class, 'export']);
            Route::put('projects/{projectId}/uat/plan', [ProjectUatController::class, 'updatePlan']);
            Route::post('projects/{projectId}/uat/sessions', [ProjectUatController::class, 'store']);
            Route::put('projects/{projectId}/uat/sessions/{sessionId}', [ProjectUatController::class, 'update']);
            Route::delete('projects/{projectId}/uat/sessions/{sessionId}', [ProjectUatController::class, 'destroy']);
            Route::get('projects/{projectId}/uat/locations/{locationId}/items', [ProjectUatController::class, 'locationItems']);
            Route::post('projects/{projectId}/uat/locations/{locationId}/items', [ProjectUatController::class, 'storeItem']);
            Route::put('projects/{projectId}/uat/items/{itemId}', [ProjectUatController::class, 'updateItem']);
            Route::delete('projects/{projectId}/uat/items/{itemId}', [ProjectUatController::class, 'destroyItem']);
            Route::patch('projects/{projectId}/uat/items/{itemId}/resolve', [ProjectUatController::class, 'resolveItem']);
            Route::patch('projects/{projectId}/uat/items/{itemId}/cancel', [ProjectUatController::class, 'cancelItem']);
            Route::post('projects/{projectId}/uat/items/{itemId}/photo', [ProjectUatController::class, 'uploadItemPhoto']);
            Route::delete('projects/{projectId}/uat/items/{itemId}/photo', [ProjectUatController::class, 'deleteItemPhoto']);

            // Project Cash Ledger (debit/credit against the project's budget)
            Route::apiResource('project-cash-transactions', ProjectCashTransactionController::class)->except(['show']);
            Route::get('projects/{projectId}/billing', [ProjectBillingController::class, 'show']);

            // Company Cash Book (debit/credit across the whole company --
            // auto-synced from every project's own ledger above, plus
            // manual entries)
            Route::put('company-cash-book/opening-balance', [CompanyCashTransactionController::class, 'updateOpeningBalance']);
            Route::get('company-cash-book/employee-options', [CompanyCashTransactionController::class, 'employeeOptions']);
            Route::apiResource('company-cash-transactions', CompanyCashTransactionController::class)->except(['show']);

            // Project Calculator
            Route::get('project-calculator/rate-setting', [ProjectRateSettingController::class, 'show']);
            Route::get('project-calculator/rate-setting/options', [ProjectRateSettingController::class, 'options']);
            Route::put('project-calculator/rate-setting', [ProjectRateSettingController::class, 'update']);
            Route::get('project-calculator/landing-page-setting', [LandingPageRateSettingController::class, 'show']);
            Route::put('project-calculator/landing-page-setting', [LandingPageRateSettingController::class, 'update']);
            Route::get('project-calculations/statistics', [ProjectCalculationController::class, 'getStatistics']);
            Route::post('project-calculations/preview', [ProjectCalculationController::class, 'preview']);
            Route::apiResource('project-calculations', ProjectCalculationController::class);

            // Flowchart routes
            Route::post('flowcharts/{id}/preview', [FlowchartController::class, 'uploadPreview']);
            Route::apiResource('flowcharts', FlowchartController::class);

            Route::get('attendances/all/paginated', [AttendanceController::class, 'getAllPaginated']);
            Route::get('attendances/statistics', [AttendanceController::class, 'getStatistics']);
            Route::get('my-attendances', [AttendanceController::class, 'getMyAttendances']);
            Route::get('my-attendance-statistics', [AttendanceController::class, 'getMyAttendanceStatistics']);
            Route::get('attendances/last-attendance', [AttendanceController::class, 'getLastAttendance']);
            Route::post('attendances/check-in', [AttendanceController::class, 'checkIn']);
            Route::post('attendances/check-out', [AttendanceController::class, 'checkOut']);
            Route::apiResource('attendances', AttendanceController::class)->only(['index', 'show', 'update']);

            Route::get('attendance-setting', [AttendanceSettingController::class, 'show']);
            Route::put('attendance-setting', [AttendanceSettingController::class, 'update']);
            // Client Screening
            Route::get('screenings', [ScreeningController::class, 'index']);
            Route::post('screenings', [ScreeningController::class, 'store']);
            Route::get('screenings/{id}', [ScreeningController::class, 'show']);
            Route::put('screenings/{id}', [ScreeningController::class, 'update']);
            Route::delete('screenings/{id}', [ScreeningController::class, 'destroy']);
            Route::post('screenings/{id}/recalculate', [ScreeningController::class, 'recalculate']);
            Route::put('screenings/{id}/items', [ScreeningController::class, 'saveItems']);
            Route::post('screenings/{id}/invite', [ScreeningController::class, 'invite']);
            Route::get('screenings/{id}/pdf', [ScreeningController::class, 'pdf']);
            Route::get('service-catalog', [ServiceCatalogController::class, 'index']);
            Route::post('service-catalog', [ServiceCatalogController::class, 'store']);
            Route::post('service-catalog/sync', [ServiceCatalogController::class, 'sync']);
            Route::put('service-catalog/{id}', [ServiceCatalogController::class, 'update']);
            Route::delete('service-catalog/{id}', [ServiceCatalogController::class, 'destroy']);
            Route::get('screening-template', [ServiceCatalogController::class, 'template']);
            Route::put('screening-template', [ServiceCatalogController::class, 'updateTemplate']);
            Route::post('screening-template/reset', [ServiceCatalogController::class, 'resetTemplate']);
            Route::get('holidays', [HolidayController::class, 'index']);
            Route::post('holidays', [HolidayController::class, 'store']);
            Route::delete('holidays/{id}', [HolidayController::class, 'destroy']);
            Route::get('payroll-setting', [PayrollSettingController::class, 'show']);
            Route::put('payroll-setting', [PayrollSettingController::class, 'update']);

            Route::apiResource('leave-requests', LeaveRequestController::class)->only(['index', 'store', 'show']);
            Route::get('leave-requests/all/paginated', [LeaveRequestController::class, 'getAllPaginated']);
            Route::get('my-leave-requests', [LeaveRequestController::class, 'getMyLeaveRequests']);
            Route::post('leave-requests/approve/{id}', [LeaveRequestController::class, 'approve']);
            Route::post('leave-requests/reject/{id}', [LeaveRequestController::class, 'reject']);
            Route::get('leave-requests/balance/my', [LeaveRequestController::class, 'getMyLeaveBalance']);
            Route::get('leave-requests/balance/{employeeId}', [LeaveRequestController::class, 'getLeaveBalance']);

            // Payroll routes
            Route::get('payrolls/statistics', [PayrollController::class, 'getStatistics']);
            Route::get('payrolls/all/paginated', [PayrollController::class, 'getAllPaginated']);
            Route::get('payrolls/check-period', [PayrollController::class, 'checkPeriod']);
            Route::post('payrolls/generate', [PayrollController::class, 'generate']);
            Route::post('payrolls/generate-thr', [PayrollController::class, 'generateThr']);
            Route::get('payrolls/{id}/statistics', [PayrollController::class, 'getPayrollStatistics']);
            Route::get('payrolls/{id}/details', [PayrollController::class, 'getDetails']); // Paginated details
            Route::get('payrolls/{id}/positions', [PayrollController::class, 'getPositions']);
            Route::get('payrolls/{id}/export-excel', [PayrollController::class, 'exportExcel']);
            Route::post('payrolls/{id}/mark-as-paid', [PayrollController::class, 'markAsPaid']);
            Route::delete('payrolls/{id}', [PayrollController::class, 'destroy']);
            Route::put('payroll-details/{id}', [PayrollController::class, 'updateDetail']);
            Route::delete('payroll-details/{id}', [PayrollController::class, 'destroyDetail']);
            Route::apiResource('payrolls', PayrollController::class)->only(['index', 'show']);

            // My Payslips routes
            Route::get('my-payslips', [PayslipController::class, 'index']);
            Route::get('my-payslips/{id}', [PayslipController::class, 'show']);
            Route::get('payslips/{id}/download', [PayslipController::class, 'download']);

            // Options routes
            Route::get('options/departments', [OptionController::class, 'getDepartments']);
            Route::get('options/employment-types', [OptionController::class, 'getEmploymentTypes']);
            Route::get('options/job-statuses', [OptionController::class, 'getJobStatuses']);
            Route::get('options/task-priorities', [OptionController::class, 'getTaskPriorities']);
            Route::get('options/task-statuses', [OptionController::class, 'getTaskStatuses']);
            Route::get('options/leave-types', [OptionController::class, 'getLeaveTypes']);
            Route::get('options/work-locations', [OptionController::class, 'getWorkLocations']);
            Route::get('options/skill-levels', [OptionController::class, 'getSkillLevels']);
            Route::get('options/ptkp-statuses', [OptionController::class, 'getPtkpStatuses']);
            Route::get('options/bank-names', [OptionController::class, 'getBankNames']);
            Route::get('options/preferred-languages', [OptionController::class, 'getPreferredLanguages']);
            Route::get('options/pph-types', [OptionController::class, 'getPphTypes']);

            // Dashboard routes
            Route::get('dashboard/statistics', [DashboardController::class, 'getStatistics']);
            Route::get('dashboard/my-statistics', [DashboardController::class, 'getEmployeeStatistics']);
            Route::get('dashboard/widgets', [DashboardWidgetController::class, 'index']);
            Route::put('dashboard/widgets/order', [DashboardWidgetController::class, 'updateOrder']);
            Route::put('dashboard/widgets/size', [DashboardWidgetController::class, 'updateSize']);
            Route::delete('dashboard/widgets/order', [DashboardWidgetController::class, 'resetOrder']);

            // Credential Account routes
            Route::get('credential-accounts/all/paginated', [CredentialAccountController::class, 'getAllPaginated']);
            Route::apiResource('credential-accounts', CredentialAccountController::class);

            // Indonesian regions (cascading address pickers; any signed-in user).
            Route::prefix('regions')
                ->where(['code' => '[0-9.]+'])
                ->group(function () {
                    Route::get('provinces', [RegionController::class, 'provinces']);
                    Route::get('provinces/{code}/regencies', [RegionController::class, 'regencies']);
                    Route::get('regencies/{code}/districts', [RegionController::class, 'districts']);
                    Route::get('districts/{code}/villages', [RegionController::class, 'villages']);
                });

            // License Manager (license keys for the owner's apps; OCCA first).
            // Admin endpoints are nested under the product code.
            Route::prefix('license-manager')
                ->where(['product' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'license' => '[0-9]+', 'activation' => '[0-9]+'])
                ->group(function () {
                    Route::get('summary', [LicenseController::class, 'overview']);
                    Route::get('expiring', [LicenseController::class, 'expiring']);
                    Route::get('events/recent', [LicenseController::class, 'recentEvents']);
                    Route::get('products/{product}/licenses/{license}/certificate', [LicenseCertificateController::class, 'download']);
                    Route::post('products/{product}/licenses/{license}/certificate/email', [LicenseCertificateController::class, 'shareByEmail'])->middleware('throttle:10,1');
                    Route::post('products/{product}/licenses/{license}/certificate/share-link', [LicenseCertificateController::class, 'shareLink']);
                    Route::apiResource('products', LicenseProductController::class)->parameters(['products' => 'product'])->names('license-manager.products');
                    // Version list (release history) of a product.
                    Route::get('products/{product}/releases', [LicenseReleaseController::class, 'index']);
                    Route::post('products/{product}/releases', [LicenseReleaseController::class, 'store']);
                    Route::get('products/{product}/releases/{release}', [LicenseReleaseController::class, 'show'])->whereNumber('release');
                    Route::put('products/{product}/releases/{release}', [LicenseReleaseController::class, 'update'])->whereNumber('release');
                    Route::delete('products/{product}/releases/{release}', [LicenseReleaseController::class, 'destroy'])->whereNumber('release');
                    Route::get('products/{product}/releases/{release}/file', [LicenseReleaseController::class, 'downloadFile'])->whereNumber('release');
                    Route::post('products/{product}/releases/{release}/file', [LicenseReleaseController::class, 'uploadFile'])->whereNumber('release');
                    Route::delete('products/{product}/releases/{release}/file', [LicenseReleaseController::class, 'deleteFile'])->whereNumber('release');
                    // iPad installer (.ipa) and its single-use install links.
                    Route::get('products/{product}/releases/{release}/ipa', [LicenseReleaseController::class, 'downloadIpa'])->whereNumber('release');
                    Route::post('products/{product}/releases/{release}/ipa', [LicenseReleaseController::class, 'uploadIpa'])->whereNumber('release');
                    Route::delete('products/{product}/releases/{release}/ipa', [LicenseReleaseController::class, 'deleteIpa'])->whereNumber('release');
                    Route::get('products/{product}/releases/{release}/install-links', [LicenseInstallLinkController::class, 'index'])->whereNumber('release');
                    Route::post('products/{product}/releases/{release}/install-links', [LicenseInstallLinkController::class, 'store'])->whereNumber('release');
                    Route::post('products/{product}/releases/{release}/install-links/{link}/revoke', [LicenseInstallLinkController::class, 'revoke'])->whereNumber(['release', 'link']);
                    Route::prefix('products/{product}/licenses')->group(function () {
                        Route::get('all/paginated', [LicenseController::class, 'getAllPaginated']);
                        Route::get('summary', [LicenseController::class, 'summary']);
                        Route::get('{license}/events', [LicenseController::class, 'events']);
                        Route::delete('{license}/activations/{activation}', [LicenseController::class, 'releaseActivation']);
                        Route::get('/', [LicenseController::class, 'index']);
                        Route::post('/', [LicenseController::class, 'store']);
                        Route::get('{license}', [LicenseController::class, 'show']);
                        Route::put('{license}', [LicenseController::class, 'update']);
                        Route::delete('{license}', [LicenseController::class, 'destroy']);
                    });
                });

            // Files Company routes
            Route::get('files-companies/all/paginated', [FilesCompanyController::class, 'getAllPaginated']);
            Route::get('files-companies/statistics', [FilesCompanyController::class, 'statistics']); // route statistics
            Route::apiResource('files-companies', FilesCompanyController::class);

            // Fixed Cost routes
            Route::get('fixed-costs/all/paginated', [FixedCostController::class, 'getAllPaginated']);
            Route::get('fixed-costs/statistic', [FixedCostController::class, 'getStatistic']);
            Route::apiResource('fixed-costs', FixedCostController::class);

            // Infrastructure Tools routes
            Route::get('infrastructure-tools/all/paginated', [InfrastructureToolController::class, 'getAllPaginated']);
            Route::apiResource('infrastructure-tools', InfrastructureToolController::class);

            // Company Finance routes
            Route::get('company-finances/all/paginated', [CompanyFinanceController::class, 'getAllPaginated']);
            // Endpoint statistic
            Route::get('company-finances/statistic', [CompanyFinanceController::class, 'getStatistic']);
            Route::apiResource('company-finances', CompanyFinanceController::class);

            // Sdm Resources routes
            Route::get('sdm-resources/all/paginated', [SdmResourceController::class, 'getAllPaginated']);
            Route::apiResource('sdm-resources', SdmResourceController::class);
            Route::apiResource('sdm-fields', SdmFieldController::class)->except(['show']);

            // Company About
            Route::apiResource('company-about', CompanyAboutController::class);

            // Analytics Sources (embedded PostHog / GA4 / Search Console
            // reports, grouped by category)
            Route::apiResource('analytics-sources', AnalyticsSourceController::class)->except(['show']);

            // Subscriptions (manual recurring billing -- maintenance,
            // domain renewal, SaaS)
            Route::get('subscriptions/summary', [SubscriptionController::class, 'summary']);
            Route::post('subscriptions/{id}/generate-invoice', [SubscriptionController::class, 'generateInvoice']);
            Route::apiResource('subscriptions', SubscriptionController::class)->except(['show']);

            // Dashboard widgets: Subscriptions & Maintenance charts
            Route::get('dashboard/insights/key-metrics', [DashboardInsightsController::class, 'keyMetrics']);
            Route::get('dashboard/insights/subscriptions', [DashboardInsightsController::class, 'subscriptions']);
            Route::get('dashboard/insights/maintenance', [DashboardInsightsController::class, 'maintenance']);

            // Maintenance Management (monthly hour quotas per client)
            Route::get('maintenance/contracts', [MaintenanceContractController::class, 'index']);
            Route::post('maintenance/contracts', [MaintenanceContractController::class, 'store']);
            Route::get('maintenance/summary', [MaintenanceContractController::class, 'summary']);
            Route::get('maintenance/contracts/{id}', [MaintenanceContractController::class, 'show']);
            Route::put('maintenance/contracts/{id}', [MaintenanceContractController::class, 'update']);
            Route::delete('maintenance/contracts/{id}', [MaintenanceContractController::class, 'destroy']);
            Route::post('maintenance/contracts/{id}/share', [MaintenanceContractController::class, 'share']);
            Route::delete('maintenance/contracts/{id}/share', [MaintenanceContractController::class, 'unshare']);
            Route::post('maintenance/contracts/{id}/balance-adjustments', [MaintenanceContractController::class, 'adjustBalance']);
            Route::get('maintenance/periods/{id}', [MaintenanceContractController::class, 'period']);
            Route::put('maintenance/periods/{id}/leftover-action', [MaintenanceContractController::class, 'setLeftoverAction']);
            Route::post('maintenance/periods/{id}/adjustments', [MaintenanceContractController::class, 'storeAdjustment']);
            Route::delete('maintenance/adjustments/{id}', [MaintenanceContractController::class, 'destroyAdjustment']);
            Route::post('maintenance/contracts/{id}/logs', [MaintenanceWorkController::class, 'storeLog']);
            Route::put('maintenance/logs/{id}', [MaintenanceWorkController::class, 'updateLog']);
            Route::delete('maintenance/logs/{id}', [MaintenanceWorkController::class, 'destroyLog']);
            Route::post('maintenance/contracts/{id}/features', [MaintenanceWorkController::class, 'storeFeature']);
            Route::put('maintenance/features/{id}', [MaintenanceWorkController::class, 'updateFeature']);
            Route::delete('maintenance/features/{id}', [MaintenanceWorkController::class, 'destroyFeature']);
            Route::post('maintenance/features/{id}/approve', [MaintenanceWorkController::class, 'approveFeature']);
            Route::post('maintenance/features/{id}/complete', [MaintenanceWorkController::class, 'completeFeature']);
            Route::post('maintenance/features/{id}/cancel', [MaintenanceWorkController::class, 'cancelFeature']);

            // Client
            Route::get('clients/all/paginated', [ClientController::class, 'getAllPaginated']);
            Route::get('clients/statistic', [ClientController::class, 'getStatistic']);
            Route::apiResource('clients', ClientController::class);

            // Leads Finder
            Route::get('leads/all/paginated', [LeadController::class, 'getAllPaginated']);
            Route::get('leads/filter-options', [LeadController::class, 'filterOptions']);
            Route::get('leads/report', [LeadController::class, 'report']);
            Route::get('leads/weekly-progress', [LeadController::class, 'weeklyProgress']);
            Route::get('leads/export', [LeadController::class, 'export']);
            Route::get('leads/import-template', [LeadController::class, 'importTemplate']);
            Route::post('leads', [LeadController::class, 'store']);
            Route::post('leads/bulk-update', [LeadController::class, 'bulkUpdate']);
            Route::post('leads/bulk-follow-ups', [LeadController::class, 'bulkScheduleFollowUps']);
            Route::post('leads/bulk-delete', [LeadController::class, 'bulkDelete']);
            Route::post('leads/delete-all', [LeadController::class, 'deleteAll']);
            Route::post('leads/import-csv', [LeadController::class, 'importCsv']);
            Route::post('leads/find-emails', [LeadController::class, 'findEmails']);
            Route::get('leads/settings', [LeadSettingController::class, 'index']);
            Route::get('leads/settings/apify', [LeadSettingController::class, 'apify']);
            Route::put('leads/settings/apify', [LeadSettingController::class, 'updateApify']);
            Route::delete('leads/settings/apify', [LeadSettingController::class, 'clearApify']);
            Route::get('leads/settings/serper', [LeadSettingController::class, 'serper']);
            Route::put('leads/settings/serper', [LeadSettingController::class, 'updateSerper']);
            Route::delete('leads/settings/serper', [LeadSettingController::class, 'clearSerper']);
            Route::put('leads/settings/message-templates', [LeadSettingController::class, 'updateMessageTemplates']);
            Route::put('leads/settings/priority', [LeadSettingController::class, 'updatePriority']);
            Route::put('leads/settings/rhythm', [LeadSettingController::class, 'updateRhythm']);
            Route::post('leads/settings/categories', [LeadSettingController::class, 'storeCategory']);
            Route::put('leads/settings/categories/{id}', [LeadSettingController::class, 'updateCategory']);
            Route::delete('leads/settings/categories/{id}', [LeadSettingController::class, 'destroyCategory']);
            Route::post('leads/settings/locations', [LeadSettingController::class, 'storeLocation']);
            Route::put('leads/settings/locations/{id}', [LeadSettingController::class, 'updateLocation']);
            Route::delete('leads/settings/locations/{id}', [LeadSettingController::class, 'destroyLocation']);
            Route::get('leads/search-runs', [LeadSearchController::class, 'index']);
            Route::get('leads/search-runs/overview', [LeadSearchController::class, 'overview']);
            Route::post('leads/search-runs', [LeadSearchController::class, 'store']);
            Route::post('leads/search-runs/{id}/cancel', [LeadSearchController::class, 'cancel']);
            Route::post('leads/{id}/convert-to-client', [LeadController::class, 'convertToClient']);
            Route::get('leads/{id}', [LeadController::class, 'show']);
            Route::put('leads/{id}', [LeadController::class, 'update']);
            Route::delete('leads/{id}', [LeadController::class, 'destroy']);

            // Konten Sosial (Facebook Page + Instagram)
            // CRM stage 1: contact history + follow-ups on leads and clients.
            Route::get('crm/follow-ups', [CrmActivityController::class, 'followUps']);
            Route::get('crm/activities', [CrmActivityController::class, 'index']);
            Route::post('crm/activities', [CrmActivityController::class, 'store']);
            Route::put('crm/activities/{id}', [CrmActivityController::class, 'update']);
            Route::delete('crm/activities/{id}', [CrmActivityController::class, 'destroy']);
            Route::post('crm/activities/{id}/follow-up-done', [CrmActivityController::class, 'completeFollowUp']);

            Route::get('social/settings', [SocialSettingController::class, 'show']);
            Route::post('social/settings/connect', [SocialSettingController::class, 'connect'])->middleware('throttle:10,1');
            Route::post('social/settings/test', [SocialSettingController::class, 'test'])->middleware('throttle:20,1');
            Route::delete('social/settings', [SocialSettingController::class, 'disconnect']);
            Route::put('social/settings/google', [SocialSettingController::class, 'updateGoogle'])->middleware('throttle:10,1');
            Route::delete('social/settings/google', [SocialSettingController::class, 'clearGoogle']);
            Route::post('social/drive/folder', [SocialPostController::class, 'driveFolder'])->middleware('throttle:30,1');
            Route::post('social/import/preview', [SocialImportController::class, 'preview'])->middleware('throttle:10,1');
            Route::post('social/import', [SocialImportController::class, 'store'])->middleware('throttle:5,1');
            Route::get('social/posts', [SocialPostController::class, 'index']);
            Route::post('social/posts', [SocialPostController::class, 'store']);
            Route::get('social/posts/{id}', [SocialPostController::class, 'show']);
            Route::put('social/posts/{id}', [SocialPostController::class, 'update']);
            Route::post('social/posts/{id}/publish', [SocialPostController::class, 'publish'])->middleware('throttle:30,1');
            Route::post('social/posts/{id}/mark', [SocialPostController::class, 'mark']);
            Route::delete('social/posts/{id}', [SocialPostController::class, 'destroy']);

            // Client Evaluations (rating)
            Route::get('clients/{clientId}/evaluations', [ClientEvaluationController::class, 'index']);
            Route::post('client-evaluations', [ClientEvaluationController::class, 'store']);
            Route::delete('client-evaluations/{id}', [ClientEvaluationController::class, 'destroy']);

            // Client Attachment
            Route::get('client-attachments/all/paginated', [ClientAttachmentController::class, 'getAllPaginated']);
            Route::apiResource('client-attachments', ClientAttachmentController::class);

            // Client Task List
            Route::get('client-task-list/all/paginated', [ClientTaskListController::class, 'getAllPaginated']);
            Route::apiResource('client-task-list', ClientTaskListController::class);

            // Client Task Payment
            Route::get('client-task-payment/all/paginated', [ClientTaskPaymentController::class, 'getAllPaginated']);
            Route::apiResource('client-task-payment', ClientTaskPaymentController::class);

            // Client Task Scope
            Route::get('client-task-scope/all/paginated', [ClientTaskScopeController::class, 'getAllPaginated']);
            Route::apiResource('client-task-scope', ClientTaskScopeController::class);

            // Client Task Pivot
            Route::get('client-task-pivot/all/paginated', [ClientTaskPivotController::class, 'getAllPaginated']);
            Route::apiResource('client-task-pivot', ClientTaskPivotController::class);

            // Reports
            Route::get('reports/attendance', [ReportController::class, 'attendance']);
            Route::get('reports/payroll', [ReportController::class, 'payroll']);
            Route::get('reports/employee', [ReportController::class, 'employee']);
            Route::get('reports/finance', [ReportController::class, 'finance']);
            Route::get('reports/pph21', [ReportController::class, 'pph21']);
            Route::get('reports/ppn', [ReportController::class, 'ppn']);
            Route::get('reports/project', [ReportController::class, 'project']);
            Route::get('reports/pph23', [ReportController::class, 'pph23']);
            Route::get('reports/subscription', [ReportController::class, 'subscription']);
            Route::get('reports/maintenance', [ReportController::class, 'maintenance']);
            Route::get('reports/documents', [ReportController::class, 'documents']);
            Route::get('reports/staff-raport', [ReportController::class, 'staffRaport']);
            Route::get('reports/staff-raport/{employeeId}/pdf', [ReportController::class, 'staffRaportPdf']);
            Route::get('reports/staff-raport/{employeeId}', [ReportController::class, 'staffRaportDetail']);
            Route::put('reports/staff-raport/{employeeId}/review', [ReportController::class, 'saveStaffRaportReview']);
            Route::get('reports/export', [ReportController::class, 'export']);
            Route::post('reports/delete-row', [ReportController::class, 'deleteRow']);
            Route::post('reports/delete-range', [ReportController::class, 'deleteByRange']);

            // Settings: Roles & Permissions
            Route::get('permissions', [RoleController::class, 'permissions']);
            Route::apiResource('roles', RoleController::class);

            // Settings: Configurable Dropdown Options
            Route::apiResource('configurable-options', ConfigurableOptionController::class)->except(['show']);

            // Settings: Per-account Staff Permissions
            Route::get('staff-accounts', [StaffPermissionController::class, 'index']);
            Route::get('staff-accounts/{employee}/permissions', [StaffPermissionController::class, 'show']);
            Route::put('staff-accounts/{employee}/permissions', [StaffPermissionController::class, 'update']);

            // Settings: Database Backup
            Route::get('backups', [BackupController::class, 'index']);
            // A full DB dump (every table, chunked reads) is heavy enough
            // that letting it be triggered without limit is a DoS vector on
            // its own, independent of anyone's login credentials.
            Route::post('backups', [BackupController::class, 'store'])->middleware('throttle:3,1');
            Route::get('backups/{id}/download', [BackupController::class, 'download']);
            // Rewrites every table in place -- at least as heavy/dangerous
            // as generating a backup, so throttled the same way.
            Route::post('backups/{id}/restore', [BackupController::class, 'restore'])->middleware('throttle:3,1');
            Route::delete('backups/{id}', [BackupController::class, 'destroy']);

            // History / Activity Log
            Route::get('history', [ActivityLogController::class, 'index']);
            Route::get('history/categories', [ActivityLogController::class, 'categories']);
            Route::get('history/statistics', [ActivityLogController::class, 'statistics']);
            Route::post('history/delete-row', [ActivityLogController::class, 'deleteRow']);
            Route::post('history/delete-range', [ActivityLogController::class, 'deleteByRange']);

            // Server Storage (VPS monitoring) routes
            Route::get('server-monitor/servers', [ServerMonitorController::class, 'index']);
            Route::post('server-monitor/servers', [ServerMonitorController::class, 'store']);
            Route::put('server-monitor/servers/{id}', [ServerMonitorController::class, 'update']);
            Route::post('server-monitor/servers/{id}/regenerate-token', [ServerMonitorController::class, 'regenerateToken']);
            Route::delete('server-monitor/servers/{id}', [ServerMonitorController::class, 'destroy']);

            // Announcements
            Route::apiResource('announcements', AnnouncementController::class)->except(['show']);
            Route::get('announcements/{id}', [AnnouncementController::class, 'show']);

            // Calendar Greetings (Settings): admin-configured list, plus an
            // ungated "today" lookup any logged-in user can hit for the
            // dashboard welcome banner.
            Route::get('greetings/today', [GreetingController::class, 'today']);
            Route::apiResource('greetings', GreetingController::class)->except(['show']);

            // Company Assets
            Route::get('my-assets', [CompanyAssetController::class, 'myAssets']);
            Route::get('company-assets/statistics', [CompanyAssetController::class, 'statistics']);
            Route::get('company-assets/next-code', [CompanyAssetController::class, 'nextCode']);
            Route::post('company-assets/{id}/assign', [CompanyAssetController::class, 'assign']);
            Route::post('company-assets/{id}/return', [CompanyAssetController::class, 'returnAsset']);
            Route::apiResource('company-assets', CompanyAssetController::class)->except(['show']);
            Route::get('company-assets/{id}', [CompanyAssetController::class, 'show']);

            // Asset Maintenance Logs
            Route::get('company-assets/{assetId}/maintenance-logs', [AssetMaintenanceLogController::class, 'index']);
            Route::post('asset-maintenance-logs', [AssetMaintenanceLogController::class, 'store']);
            Route::delete('asset-maintenance-logs/{id}', [AssetMaintenanceLogController::class, 'destroy']);

            // Suppliers -- minimal, backs the Company Asset "supplier" quick-add picker only
            Route::get('suppliers', [SupplierController::class, 'index']);
            Route::post('suppliers', [SupplierController::class, 'store']);
            Route::delete('suppliers/{id}', [SupplierController::class, 'destroy']);

            // Resignation / Offboarding
            Route::get('resignations', [EmployeeResignationController::class, 'index']);
            Route::get('employees/{employeeId}/resignation', [EmployeeResignationController::class, 'show']);
            Route::post('employees/{employeeId}/resignation', [EmployeeResignationController::class, 'store']);
            Route::post('resignations/{id}/complete', [EmployeeResignationController::class, 'complete']);

            // Performance Reviews
            Route::get('my-performance-reviews', [PerformanceReviewController::class, 'myReviews']);
            Route::post('performance-reviews/{id}/acknowledge', [PerformanceReviewController::class, 'acknowledge']);
            Route::apiResource('performance-reviews', PerformanceReviewController::class);

            // Notifications
            Route::get('notifications', [NotificationController::class, 'index']);
            Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('notifications/{id}/read', [NotificationController::class, 'markAsRead']);
            Route::post('notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);

            // Global search
            Route::get('search', [SearchController::class, 'search']);

            // =====================================================================
            // Document Letters (frontend "Document Letters" menu / DocumentsHub.vue)
            // Sub-modules below are ordered to match the hub's card order:
            // Surat-Surat, Invoice, Payment Receipt, Purchase Order, Official
            // Memo, Meeting Note, Sertifikat.
            // =====================================================================

            // Document Letters: Letters (Surat)
            Route::get('letters/{id}/export-pdf', [LetterController::class, 'exportPdf']);
            // Annual archive: every document of a type in one year as one PDF
            Route::get('annual-archive/options', [AnnualArchiveController::class, 'options']);
            Route::post('annual-archive/export', [AnnualArchiveController::class, 'export'])->middleware('throttle:6,1');
            Route::post('letters/{id}/cancel', [LetterController::class, 'cancel']);
            Route::apiResource('letters', LetterController::class);

            // Proposal Penawaran routes
            Route::post('proposals/images', [ProposalController::class, 'uploadImage']);
            Route::post('proposals/{id}/duplicate', [ProposalController::class, 'duplicate']);
            Route::post('proposals/{id}/share', [ProposalController::class, 'share']);
            Route::post('proposals/{id}/share/email', [ProposalController::class, 'shareByEmail']);
            Route::delete('proposals/{id}/share', [ProposalController::class, 'unshare']);
            Route::get('proposals/{id}/export-pdf', [ProposalController::class, 'exportPdf']);
            Route::apiResource('proposals', ProposalController::class);

            // Document Letters: Letters reference tables (Letter Codes, Division Codes)
            Route::apiResource('letter-codes', LetterCodeController::class)->only(['index', 'store', 'update', 'destroy']);
            Route::apiResource('division-codes', DivisionCodeController::class)->only(['index', 'store', 'update', 'destroy']);

            // Document Letters: Invoices
            Route::get('invoices/summary', [DocumentSummaryController::class, 'invoices']);
            Route::get('invoices/{id}/export-pdf', [InvoiceController::class, 'exportPdf']);
            Route::post('invoices/{id}/mark-as-paid', [InvoiceController::class, 'markAsPaid']);
            Route::post('invoices/{id}/cancel', [InvoiceController::class, 'cancel']);
            Route::apiResource('invoices', InvoiceController::class);

            // Document Letters: Invoices reference table (Bank Accounts for Payment & Tax)
            Route::apiResource('bank-accounts', BankAccountController::class)->only(['index', 'store', 'update', 'destroy']);

            // Document Letters: Payment Receipts
            Route::get('payment-receipts/summary', [DocumentSummaryController::class, 'paymentReceipts']);
            Route::get('payment-receipts/{id}/export-pdf', [PaymentReceiptController::class, 'exportPdf']);
            Route::post('payment-receipts/{id}/cancel', [PaymentReceiptController::class, 'cancel']);
            Route::apiResource('payment-receipts', PaymentReceiptController::class);

            // Document Letters: Purchase Orders
            Route::get('purchase-orders/summary', [DocumentSummaryController::class, 'purchaseOrders']);
            Route::get('purchase-orders/{id}/export-pdf', [PurchaseOrderController::class, 'exportPdf']);
            Route::post('purchase-orders/{id}/cancel', [PurchaseOrderController::class, 'cancel']);
            Route::apiResource('purchase-orders', PurchaseOrderController::class);

            // Document Letters: Official Memo (Nota Dinas) -- approval workflow,
            // recipient is always Finance Manager (the sole approver)
            Route::post('document-letters/{id}/submit', [DocumentLetterController::class, 'submit']);
            Route::post('document-letters/{id}/approve', [DocumentLetterController::class, 'approve']);
            Route::post('document-letters/{id}/reject', [DocumentLetterController::class, 'reject']);
            Route::get('document-letters/{id}/export-pdf', [DocumentLetterController::class, 'exportPdf']);
            Route::apiResource('document-letters', DocumentLetterController::class)->only(['index', 'store', 'show', 'update', 'destroy']);

            // Document Letters: Meeting Note -- shared repository restricted to
            // Manager/Operational Director/HR/Finance Manager, with per-user
            // pin-to-dashboard and polling-based presence
            Route::get('meeting-notes/pinned', [MeetingNoteController::class, 'pinned']);
            Route::post('meeting-notes/{id}/pin', [MeetingNoteController::class, 'togglePin']);
            Route::post('meeting-notes/{id}/heartbeat', [MeetingNoteController::class, 'heartbeat']);
            Route::get('meeting-notes/{id}/viewers', [MeetingNoteController::class, 'viewers']);
            Route::get('meeting-notes/{id}/export-pdf', [MeetingNoteController::class, 'exportPdf']);
            Route::apiResource('meeting-notes', MeetingNoteController::class)->only(['index', 'store', 'show', 'update', 'destroy']);

            Route::get('meeting-notes/{meetingNoteId}/comments', [MeetingNoteCommentController::class, 'index']);
            Route::post('meeting-notes/{meetingNoteId}/comments', [MeetingNoteCommentController::class, 'store']);
            Route::delete('meeting-note-comments/{id}', [MeetingNoteCommentController::class, 'destroy']);

            // Document Letters: Staff Tasks -- shared repository restricted
            // to Superadmin/Manager/Finance Manager/Operational Director,
            // assignable to all staff or hand-picked staff, with each
            // assignee tracking their own status.
            Route::get('my-staff-tasks', [StaffTaskController::class, 'myTasks']);
            Route::get('staff-tasks/staff-options', [StaffTaskController::class, 'staffOptions']);
            Route::get('staff-tasks/summary', [StaffTaskController::class, 'summary']);
            Route::patch('staff-tasks/{id}/status', [StaffTaskController::class, 'updateMyStatus']);
            Route::apiResource('staff-tasks', StaffTaskController::class)->only(['index', 'store', 'show', 'update', 'destroy']);

            Route::get('staff-tasks/{staffTaskId}/comments', [StaffTaskCommentController::class, 'index']);
            Route::post('staff-tasks/{staffTaskId}/comments', [StaffTaskCommentController::class, 'store']);
            Route::delete('staff-task-comments/{id}', [StaffTaskCommentController::class, 'destroy']);

            // Generated documents (PDF) settings, e.g. degrees in signatory names
            Route::get('document-setting', [DocumentSettingController::class, 'show']);
            Route::put('document-setting', [DocumentSettingController::class, 'update']);

            // Document Letters: Certificates
            Route::get('certificate-setting', [CertificateSettingController::class, 'show']);
            Route::put('certificate-setting', [CertificateSettingController::class, 'update']);
            Route::apiResource('certificate-templates', CertificateTemplateController::class)->only(['index', 'store', 'destroy']);
            Route::get('certificates/statistics', [CertificateController::class, 'getStatistics']);
            Route::get('certificates/employee-options', [CertificateController::class, 'employeeOptions']);
            Route::post('certificates/preview-number', [CertificateController::class, 'previewNumber']);
            // PDF rendering (and ZIP bundling for bulk requests up to 500
            // recipients) is CPU/IO-heavy enough to be a DoS vector if it
            // can be fired without limit; 10/min is generous for legitimate
            // bulk-generation usage while still bounding the worst case.
            Route::post('certificates/generate', [CertificateController::class, 'generate'])->middleware('throttle:10,1');
            Route::get('certificates/{id}/download', [CertificateController::class, 'download']);
            Route::apiResource('certificates', CertificateController::class)->only(['index', 'show', 'destroy']);
        });
    });
