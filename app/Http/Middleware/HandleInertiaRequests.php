<?php

namespace App\Http\Middleware;

use App\Models\BusinessObject;
use App\Models\ProjectNotification;
use App\Models\TenderNotification;
use App\Support\BusinessWorkspace;
use App\Support\FinanceShipmentAccess;
use App\Support\HubAccess;
use App\Support\QuotationAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $user = $request->user();
        $permissions = $user ? $user->permissionKeys() : [];
        $passwordOnly = $user?->isTimebookOperator() ?? false;
        $workbenchOnly = $user?->isWorkbenchTechnician() ?? false;
        if ($workbenchOnly) {
            abort_unless($request->routeIs('home', 'dashboard', 'visualization',
                'production-workbench', 'production-workbench.*', 'material-arrivals.*', 'template-accessories.*', 'settings.*', 'logout', 'login', 'login.store'), 403);
        }
        if ($passwordOnly) {
            abort_unless($request->routeIs('timebook.*', 'ai.index', 'ai.messages', 'ai.conversations.show',
                'ai.runs.store', 'ai.runs.show', 'ai.runs.events', 'ai.runs.cancel',
                'settings.index', 'settings.email', 'settings.password', 'logout', 'miniapp.session.*'), 403);
        }

        if ($request->routeIs('production-workbench.*', 'material-arrivals.workbench', 'material-arrivals.state', 'material-arrivals.mutate', 'material-arrivals.preferences', 'material-arrivals.export',
            'template-accessories.workbench', 'template-accessories.state', 'template-accessories.mutate', 'template-accessories.preferences', 'template-accessories.export')) {
            return parent::share($request);
        }

        if ($request->is('procurement-hub', 'procurement-hub/*')) {
            $canRead = HubAccess::canRead($user);
            $canManage = HubAccess::canManage($user);
            $navigation = [
                ['key' => 'hub', 'label' => '招采信息', 'href' => route('hub.index'), 'exact' => true, 'visible' => $canRead],
                ['key' => 'hub-batches', 'label' => '上传批次', 'href' => route('hub.batches'), 'visible' => $canRead],
                ['key' => 'hub-clients', 'label' => '采集端管理', 'href' => route('hub.clients'), 'visible' => $canManage],
                ['key' => 'workspace', 'label' => '返回工作台', 'href' => route('dashboard'), 'visible' => true],
            ];
        }

        return [
            ...parent::share($request),
            'auth' => [
                'password_only' => $passwordOnly,
                'user' => $user ? $user->only('id', 'name', 'email', 'is_password_changed') : null,
                'roles' => $user ? $user->roles->sortBy('label')->map->only(['id', 'name', 'label'])->values() : [],
                'permissions' => $permissions,
                'settings_url' => $user ? route('settings.index') : null,
            ],
            'nav' => $navigation ?? ($user ? $this->navigation($request, $permissions) : []),
            'notificationUnreadCount' => fn () => $user && ! $passwordOnly && ! $workbenchOnly
                ? $this->unreadNotificationCount($user->id)
                : 0,
            'flash' => ['status' => fn () => $request->session()->get('status')],
        ];
    }

    private function unreadNotificationCount(int $userId): int
    {
        $notifications = ProjectNotification::query()
            ->select(['user_id', 'status', 'read_at'])
            ->unionAll(
                TenderNotification::query()->select(['user_id', 'status', 'read_at']),
            );

        return DB::query()
            ->fromSub($notifications, 'notifications')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereNull('read_at')
            ->count();
    }

    private function navigation(Request $request, array $permissions): array
    {
        $can = fn (string $permission) => in_array($permission, $permissions, true);
        $roles = $request->user()?->roles->pluck('name')->all() ?? [];
        if (in_array('timebook_operator', $roles, true)) {
            return [
                ['key' => 'timebook', 'label' => '工日簿', 'href' => route('timebook.index'), 'visible' => $can('timebook.view'), 'mobile_priority' => 25],
                ['key' => 'ai', 'label' => 'AI 数据助手', 'href' => route('ai.index'), 'visible' => (bool) config('ai.harness_v2') && $can('ai.harness.view'), 'mobile_priority' => 60],
                ['key' => 'settings', 'label' => '用户设置', 'href' => route('settings.index'), 'visible' => true, 'mobile_priority' => 90],
            ];
        }
        if ($request->user()?->isWorkbenchTechnician()) {
            return [
                ['key' => 'dashboard', 'label' => '主面板', 'href' => route('dashboard'), 'visible' => $can('material-arrivals.view') || $can('template-accessories.view'), 'mobile_priority' => 10],
                ['key' => 'production-workbench', 'label' => '生产管理工作台', 'href' => route('production-workbench'), 'visible' => $can('material-arrivals.view') || $can('template-accessories.view'), 'mobile_priority' => 20],
                ['key' => 'settings', 'label' => '账号设置', 'href' => route('settings.index'), 'visible' => true, 'mobile_priority' => 90],
            ];
        }
        $objects = BusinessObject::query()
            ->whereIn('key', BusinessWorkspace::TABLE_OBJECT_KEYS)
            ->withCount(['records as new_task_count' => function ($query) use ($roles): void {
                $query->whereNotNull('workflow_key')->whereNull('workflow_seen_at');
                if (! in_array('admin', $roles, true)) {
                    $query->where(function ($targets) use ($roles): void {
                        foreach ($roles as $role) {
                            $targets->orWhereJsonContains('workflow_target_roles', $role);
                        }
                    });
                }
            }])
            ->orderBy('sort_order')
            ->get()
            ->filter(fn (BusinessObject $object) => $can("object.{$object->key}.view")
                && ($object->key !== 'project_business_summary' || $can('object.project.view')))
            ->values();

        $approvalUi = in_array('admin', $roles, true) || $request->user()->isCashier();

        return [
            ['key' => 'dashboard', 'label' => '经营大盘', 'href' => route('dashboard'), 'visible' => $can('dashboard.view'), 'mobile_priority' => 10],
            ['key' => 'visualization', 'label' => '可视化大盘', 'href' => route('home'), 'exact' => true, 'visible' => $can('dashboard.view'), 'mobile_priority' => 45],
            ['key' => 'reimbursements', 'label' => $approvalUi ? '报销与审批' : '报销申请', 'href' => route('reimbursements.index', $approvalUi ? ['workspace' => 'approval'] : []), 'visible' => true, 'mobile_priority' => 35],
            ['key' => 'notifications', 'label' => '通知中心', 'href' => route('notifications.index'), 'visible' => true, 'mobile_priority' => 40],
            [
                'key' => 'ontology',
                'label' => '本体工作台',
                'href' => route('objects.index'),
                'visible' => $objects->isNotEmpty(),
                'mobile_priority' => 50,
                'children' => $objects
                    ->groupBy('group')
                    ->map(fn ($items, string $group) => [
                        'label' => $group,
                        'items' => $items->map(fn (BusinessObject $object) => [
                            'label' => $object->label,
                            'href' => route('objects.index', $object->key),
                            'new_task_count' => (int) $object->new_task_count,
                        ])->values(),
                    ])
                    ->values(),
            ],
            ['key' => 'settings', 'label' => '用户设置', 'href' => route('settings.index'), 'visible' => true, 'mobile_priority' => 90],
            ['key' => 'rbac', 'label' => '用户与权限', 'href' => route('rbac.index'), 'visible' => $can('rbac.manage'), 'mobile_priority' => 80],
            ['key' => 'hub', 'exact' => true, 'label' => '招采信息中心', 'href' => route('hub.index'), 'visible' => HubAccess::canRead($request->user()), 'mobile_priority' => 65],
            ['key' => 'ai', 'label' => 'AI 数据助手', 'href' => route('ai.index'), 'visible' => (bool) config('ai.harness_v2') && $can('ai.harness.view'), 'mobile_priority' => 60],
            ...($can('timebook.view') ? [['key' => 'timebook', 'label' => '工日簿', 'href' => route('timebook.index'), 'visible' => true, 'mobile_priority' => 25]] : []),
            ['key' => 'production-workbench', 'label' => '生产管理工作台', 'href' => route('production-workbench'), 'visible' => $can('material-arrivals.view') || $can('template-accessories.view'), 'mobile_priority' => 20],
            ['key' => 'finance-shipments', 'label' => '财务工作台', 'href' => route('finance-shipments.index'), 'visible' => app(FinanceShipmentAccess::class)->allows($request->user()), 'mobile_priority' => 63],
            [
                'key' => 'support-library', 'label' => '钢箱梁工作台',
                'href' => $can('steel-girder-projects.view') ? route('steel-girder-projects.index') : route('support-library.index'),
                'visible' => $can('support-library.view') || $can('steel-girder-projects.view'), 'mobile_priority' => 64,
                'children' => [['label' => '工作内容', 'items' => array_values(array_filter([
                    $can('steel-girder-projects.view') ? ['label' => '项目管理', 'href' => route('steel-girder-projects.index')] : null,
                    $can('support-library.view') ? ['label' => '支架检索', 'href' => route('support-library.index')] : null,
                    $can('steel-girder-projects.view') && $can('steel-girder-projects.manage') ? ['label' => '演示发布', 'href' => route('steel-girder-projects.demos.index')] : null,
                ]))]],
            ],
            ['key' => 'quotations', 'label' => '参考报价', 'href' => route('quotations.index'), 'visible' => config('quotation.web_enabled') === true && QuotationAccess::allows($request->user()), 'mobile_priority' => 62],
            ...(in_array('admin', $roles, true) ? [
                ['key' => 'website-inquiries', 'label' => '官网咨询', 'href' => route('website.inbox.index'), 'visible' => true, 'mobile_priority' => 75],
            ] : []),
        ];
    }
}
