<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class PermissionSeeder extends Seeder
{
    private $permissions = [
        'dashboard' => [
            'menu',
            'view',
        ],

        'profile' => [
            'menu',
            'view',
        ],

        'team' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'view',
        ],

        'employee' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            // Deactivate / reactivate the employee's login (no other change).
            'account-status',
        ],

        'project' => [
            'menu',
            'statistic',
            'list',
            'create',
            'edit',
            'delete',
            'export',
        ],

        // Cash ledger (debit/credit) recorded against a project's budget --
        // 'list' gates viewing it (open to anyone who can view the
        // project), while create/edit/delete are additionally restricted
        // in ProjectCashTransactionController to that project's own
        // Project Leader (or manager/superadmin), since "leader" is
        // per-project and can't be expressed as a role permission alone.
        'project-expense' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        // Company-wide cash book -- real debit/credit transactions as they
        // actually happen (distinct from Company Finance, which tracks
        // planned/budgeted costs). 'create' also gates setting the ledger's
        // opening balance. Auto-synced entries mirrored in from a
        // project's own cash ledger can only be edited/deleted from that
        // project (see CompanyCashTransactionController), regardless of
        // this permission.
        'company-cash-book' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'task' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'attendance' => [
            'menu',
            'list',
            // Correct a staff member's record from Attendance Records --
            // Manager, Operational Director and Finance Manager.
            'edit',
            'my-attendances',
            'my-statistics',
            'check-in',
            'check-out',
            'last-attendance',
        ],

        'leave-request' => [
            'menu',
            'list',
            'create',
            'approve',
            'my-requests',
        ],

        'payroll' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'process',
            'statistics',
        ],

        'payslip' => [
            'view',
        ],

        'company-about' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'credential-account' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        // License Manager: license keys for the owner's apps (OCCA first,
        // more on the Products page). Granted to Super Admin and Manager through
        // their "all except" sets in RolePermissionSeeder; no other role
        // gets them by default. Existing databases were renamed from
        // occa-license-* by a migration.
        // Products (apps) are managed with the same permissions: create /
        // edit (incl. icon, terms, on / off) / delete.
        'license-manager' => [
            'menu',
            'list',
            'view',
            'create',
            'edit',
            'delete',
        ],

        // License Manager › Versions: the version list of each product
        // (features and bug fixes per version) and its installers (.dmg).
        // download = the stored installer files. Same roles as
        // license-manager (a migration copies them on existing databases).
        'license-release' => [
            'menu',
            'list',
            'view',
            'create',
            'edit',
            'delete',
            'download',
        ],

        'company-finance' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'statistic',
        ],

        'project-calculator' => [
            'menu',
            'create',
            'edit',
            'delete',
            'settings',
        ],

        // Proposal Penawaran documents under Business Documents.
        'proposal' => [
            'menu',
            'create',
            'edit',
            'delete',
        ],

        // Flowchart builder under Tools.
        'flowchart' => [
            'menu',
            'create',
            'edit',
            'delete',
        ],

        'fixed-cost' => [
            'list',
            'create',
            'edit',
            'delete',
        ],

        'infrastructure-tool' => [
            'list',
            'create',
            'edit',
            'delete',
        ],

        'sdm-resource' => [
            'list',
            'create',
            'edit',
            'delete',
        ],

        'sdm-field' => [
            'menu',
            'create',
            'edit',
            'delete',
        ],

        'files-company' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'report' => [
            'menu',
            'view',
            'export',
        ],

        'role' => [
            'menu',
            'view',
            'create',
            'edit',
            'delete',
        ],

        'option' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'staff-permission' => [
            'menu',
            'list',
            'edit',
        ],

        'purchase-order' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'invoice' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'payment-receipt' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'letter' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'document-letter' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'approve',
        ],

        'meeting-note' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'pin',
        ],

        'staff-task' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'staff-raport' => [
            'menu',
            'list',
            'export',
            // Optional closing note before downloading (Manager / OD / Finance).
            'review',
        ],

        'attendance-setting' => [
            'edit',
        ],

        // Superadmin/Manager only, same restriction as attendance-setting-edit
        // above (see RolePermissionSeeder -- neither Finance nor HR/Operational
        // Director's permission grants reference a 'payroll-setting' prefix or
        // explicit entry, so they never get it).
        'payroll-setting' => [
            'edit',
        ],

        // Superadmin/Manager only (no other role's grants carry this
        // prefix): app-wide PDF settings such as degrees in signatory names.
        'document-setting' => [
            'edit',
        ],

        'certificate' => [
            'menu',
            'list',
            'create',
            'delete',
        ],

        // Manual recurring billing (maintenance/domain/SaaS) -- Manager,
        // Finance Manager, Operational Director, Superadmin only (see
        // RolePermissionSeeder; HR is deliberately excluded).
        'subscription' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'generate-invoice',
        ],

        // Maintenance Management: monthly hour quotas per client contract.
        // "log" records worked hours, "adjust" changes quotas/balance and a
        // month's leftover handling, "share" manages the client's link.
        'maintenance' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'log',
            'adjust',
            'share',
        ],

        // Client Screening: needs questionnaire (team- or client-filled) that
        // recommends Rate Card services. "share" makes invite links,
        // "settings" manages the service catalog and the questionnaire.
        'screening' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'share',
            'settings',
        ],

        'leads' => [
            'menu', 'list', 'edit', 'delete', 'search', 'convert', 'setting',
        ],
        // Social content: posts to the Facebook Page + Instagram (Graph API).
        'social' => [
            'menu', 'list', 'create', 'edit', 'delete', 'publish', 'setting',
        ],
        'clients' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'attachment-list',
            'attachment-create',
            'attachment-edit',
            'attachment-delete',
            'task-list',
            'task-list-create',
            'task-list-edit',
            'task-list-delete',
            'task-scope-list',
            'task-scope-create',
            'task-scope-edit',
            'task-scope-delete',
            'task-payment-list',
            'task-payment-create',
            'task-payment-edit',
            'task-payment-delete',
            'task-pivot-list',
            'task-pivot-create',
            'task-pivot-edit',
            'task-pivot-delete',
            'evaluation-list',
            'evaluation-create',
            'evaluation-delete',
        ],

        'backup' => [
            'list',
            'create',
            'delete',
            'restore',
        ],

        'history' => [
            'menu',
            'view',
        ],

        // VPS disk usage page under Insights.
        'server-storage' => [
            'menu',
            'view',
            // Add / rename / re-token / remove monitored VPSes.
            'manage',
        ],

        'announcement' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        'asset' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'assign',
            'my-assets',
            'maintenance-list',
            'maintenance-create',
            'maintenance-delete',
        ],

        'performance-review' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
            'my-reviews',
            'acknowledge',
        ],

        // Configuration for the Calendar Greetings shown on the dashboard
        // welcome banner (national holidays, birthdays, meeting reminders,
        // etc). Viewing today's greeting itself needs no permission -- see
        // GET /greetings/today in routes/api.php -- these only gate the
        // Settings screen that manages the list.
        'greeting' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],

        // Gates whether a user can add a given widget to their own
        // dashboard at all (see App\Support\DashboardWidgetRegistry).
        // Which widgets are actually on their dashboard, and in what
        // order, is a separate per-user preference (dashboard_widget_layouts).
        'widget' => [
            'key-metrics',
            'project-budget',
            'project-realized',
            'search-section',
            'sticky-notes',
            'projects-at-risk',
            'latest-employees',
            'latest-teams',
            'quick-links',
            'system-settings-links',
            'pending-leave-requests',
            'employee-statistics',
            'system-stats',
            'recent-activity',
            'upcoming-tasks',
            'subscriptions',
            'maintenance',
            'follow-ups',
        ],

        // Analytics monitoring page (embedded PostHog / GA4 / Search
        // Console reports, grouped by category) -- Manager, Finance
        // Manager, Operational Director, and Super Admin only.
        'analytics' => [
            'menu',
            'list',
            'create',
            'edit',
            'delete',
        ],
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ($this->permissions as $key => $value) {
            foreach ($value as $permission) {
                Permission::firstOrCreate([
                    'name' => $key.'-'.$permission,
                    'guard_name' => 'sanctum',
                ]);
            }
        }
    }
}
