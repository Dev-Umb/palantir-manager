import { Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    BarChart3,
    Bell,
    Bot,
    Box,
    CalendarClock,
    ChevronLeft,
    ChevronRight,
    ClipboardCheck,
    CornerDownLeft,
    Database,
    Factory,
    Layers,
    LayoutDashboard,
    LogOut,
    Menu,
    MessageSquare,
    PanelLeftClose,
    PanelLeftOpen,
    Radar,
    ReceiptText,
    Search,
    Settings,
    ShieldCheck,
    Tag,
    Truck,
    UserRound,
    X,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { businessText } from '../businessLanguage';
import { useDialogFocus } from './useDialogFocus';

const iconFor = {
    dashboard: LayoutDashboard,
    visualization: BarChart3,
    notifications: Bell,
    reimbursements: ReceiptText,
    approvals: ClipboardCheck,
    ontology: Database,
    hub: Radar,
    'hub-batches': Layers,
    'hub-clients': Factory,
    workspace: ArrowLeft,
    quotations: Tag,
    'website-inquiries': MessageSquare,
    'finance-shipments': Truck,
    'production-workbench': Factory,
    'support-library': Layers,
    rbac: ShieldCheck,
    settings: Settings,
    ai: Bot,
    timebook: CalendarClock,
};

const NAV_SECTION_DEFINITIONS = [
    { key: 'overview', label: '概览与洞察', keys: ['dashboard', 'visualization', 'notifications'] },
    { key: 'business', label: '核心业务', keys: ['ontology', 'hub', 'hub-batches', 'hub-clients', 'quotations', 'website-inquiries'] },
    { key: 'finance', label: '财务与审批', keys: ['reimbursements', 'approvals', 'finance-shipments'] },
    { key: 'production', label: '生产与工程', keys: ['production-workbench', 'support-library', 'timebook', 'team-log'] },
    { key: 'ai', label: '智能协同', keys: ['ai'] },
];

const SYSTEM_NAV_KEYS = ['rbac', 'settings'];

function groupDesktopNav(visibleNav) {
    const workspaceReturn = visibleNav.find((item) => item.key === 'workspace');
    if (workspaceReturn) {
        const hubItems = visibleNav.filter((item) => item.key !== 'workspace');
        const sections = [];
        if (hubItems.length > 0) {
            sections.push({ key: 'hub-workspace', label: '招采信息中心', items: hubItems });
        }
        sections.push({ key: 'hub-return', label: '返回主平台', items: [workspaceReturn], system: true });
        return sections;
    }

    const sections = NAV_SECTION_DEFINITIONS.map((section) => ({
        key: section.key,
        label: section.label,
        items: section.keys
            .map((navKey) => visibleNav.find((item) => item.key === navKey))
            .filter(Boolean),
    })).filter((section) => section.items.length > 0);

    const mappedKeys = new Set([
        ...NAV_SECTION_DEFINITIONS.flatMap((section) => section.keys),
        ...SYSTEM_NAV_KEYS,
    ]);
    const otherItems = visibleNav.filter((item) => !mappedKeys.has(item.key));
    if (otherItems.length > 0) {
        sections.push({ key: 'other', label: '其他入口', items: otherItems });
    }

    const systemItems = SYSTEM_NAV_KEYS
        .map((navKey) => visibleNav.find((item) => item.key === navKey))
        .filter(Boolean);
    if (systemItems.length > 0) {
        sections.push({ key: 'system', label: '系统管理', items: systemItems, system: true });
    }

    return sections;
}

export default function Layout({ title, eyebrow, children, aside, immersive = false, hideHeader = false, hidePasswordReminder = false, cockpit = false, presentation = false }) {
    const page = usePage();
    const { auth, nav, flash, notificationUnreadCount = 0 } = page.props;
    const passwordChangeRequired = auth.user?.is_password_changed === false || auth.password_only;
    const visibleNav = useMemo(() => (nav || []).filter((item) => item.visible), [nav]);
    const navSections = useMemo(() => groupDesktopNav(visibleNav), [visibleNav]);
    const showSectionHeaders = navSections.length > 1;
    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
    const [railCollapsed, setRailCollapsed] = useState(false);
    const [compactRail, setCompactRail] = useState(() => {
        try { return window.localStorage.getItem('palantir.rail-compact') === 'true'; } catch { return false; }
    });
    const [quickJumpOpen, setQuickJumpOpen] = useState(false);
    const collapsed = cockpit && (railCollapsed || presentation);
    const isCompact = !cockpit && compactRail;
    const [forcedMobile, setForcedMobile] = useState(() => {
        try { return window.localStorage.getItem('palantir.mobile-layout') === 'true'; } catch { return false; }
    });
    useEffect(() => {
        document.documentElement.dataset.mobileLayout = String(forcedMobile);
        try { window.localStorage.setItem('palantir.mobile-layout', String(forcedMobile)); } catch { /* Browser storage may be disabled. */ }
        return () => { delete document.documentElement.dataset.mobileLayout; };
    }, [forcedMobile]);
    useEffect(() => {
        try { window.localStorage.setItem('palantir.rail-compact', String(compactRail)); } catch { /* Browser storage may be disabled. */ }
    }, [compactRail]);

    const preferredMobileKeys = ['dashboard', 'notifications', 'ontology'];
    const mobilePrimary = preferredMobileKeys
        .map((key) => visibleNav.find((item) => item.key === key))
        .filter(Boolean);
    const mobileFallback = [...visibleNav]
        .filter((item) => !mobilePrimary.includes(item))
        .sort((left, right) => (left.mobile_priority || 100) - (right.mobile_priority || 100));

    mobilePrimary.push(...mobileFallback.slice(0, Math.max(0, 3 - mobilePrimary.length)));
    const mobileSecondary = visibleNav.filter((item) => !mobilePrimary.includes(item));
    const secondaryActive = mobileSecondary.some((item) => isNavItemActive(page.url, item));

    const notificationsNav = visibleNav.find((item) => item.key === 'notifications');
    const activeSectionAndItem = useMemo(() => {
        for (const section of navSections) {
            const match = section.items.find((item) => isNavItemActive(page.url, item));
            if (match) {
                return { section: section.label, item: businessText(match.label) };
            }
        }
        return null;
    }, [navSections, page.url]);

    useEffect(() => {
        setMobileMenuOpen(false);
        setQuickJumpOpen(false);
    }, [page.url]);

    useEffect(() => {
        if (!mobileMenuOpen) return undefined;

        function closeOnEscape(event) {
            if (event.key === 'Escape') setMobileMenuOpen(false);
        }

        document.addEventListener('keydown', closeOnEscape);
        return () => document.removeEventListener('keydown', closeOnEscape);
    }, [mobileMenuOpen]);

    useEffect(() => {
        if (cockpit || visibleNav.length === 0) return undefined;

        function handleShortcut(event) {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                setQuickJumpOpen((current) => !current);
            }
        }

        document.addEventListener('keydown', handleShortcut);
        return () => document.removeEventListener('keydown', handleShortcut);
    }, [cockpit, visibleNav.length]);

    function logout() {
        setMobileMenuOpen(false);
        router.post('/logout');
    }

    const breadcrumbPrimary = eyebrow || activeSectionAndItem?.section || '鑫源昌智造中枢';
    const breadcrumbSecondary = title || activeSectionAndItem?.item || '';
    const showTopbar = !cockpit && !immersive && visibleNav.length > 0;

    return (
        <div className={`app-shell ${cockpit ? 'cockpit-shell' : ''} ${collapsed ? 'cockpit-rail-collapsed' : ''} ${isCompact ? 'rail-compact' : ''}`}>
            {cockpit && <button type="button" className="cockpit-rail-tab" aria-label={collapsed ? '展开菜单' : '折叠菜单'} aria-expanded={!collapsed} aria-controls="cockpit-desktop-rail" title={collapsed ? '展开菜单' : '折叠菜单'} disabled={presentation} onClick={() => setRailCollapsed((current) => !current)}>{collapsed ? <ChevronRight size={17} /> : <ChevronLeft size={17} />}</button>}
            <aside id={cockpit ? 'cockpit-desktop-rail' : undefined} className="rail desktop-rail" inert={collapsed ? true : undefined}>
                <div className="brand-lockup">
                    <span className="brand-mark"><Box size={17} /></span>
                    <span className="brand-title">鑫源昌智造中枢</span>
                    {!cockpit && (
                        <button
                            type="button"
                            className="rail-compact-toggle"
                            aria-label={isCompact ? '展开侧栏' : '收起侧栏'}
                            aria-expanded={!isCompact}
                            title={isCompact ? '展开侧栏' : '收起侧栏'}
                            onClick={() => setCompactRail((current) => !current)}
                        >
                            {isCompact ? <PanelLeftOpen size={15} /> : <PanelLeftClose size={15} />}
                        </button>
                    )}
                </div>
                <nav className="nav-list" aria-label="主导航">
                    {navSections.map((section) => (
                        <div key={section.key} className={`nav-section ${section.system ? 'nav-section-system' : ''}`}>
                            {showSectionHeaders && <div className="nav-section-label">{section.label}</div>}
                            {section.items.map((item) => {
                                const itemLabel = businessText(item.label);
                                const Icon = iconFor[item.key] || LayoutDashboard;
                                const open = (cockpit && item.key === 'visualization') || isNavItemActive(page.url, item);
                                const moduleGroups = (item.children || []).filter((group) => group.items?.length > 0);
                                return (
                                    <div key={item.href} className="nav-group">
                                        <Link href={item.href} className={`nav-item ${open ? 'active' : ''}`} title={itemLabel}>
                                            <Icon size={17} aria-hidden="true" />
                                            <span>{itemLabel}</span>
                                            {item.key === 'notifications' && notificationUnreadCount > 0 && (
                                                <b className="nav-badge" aria-label={`${notificationUnreadCount} 条未读通知`}>
                                                    {notificationUnreadCount > 99 ? '99+' : notificationUnreadCount}
                                                </b>
                                            )}
                                        </Link>
                                        {!isCompact && open && item.key === 'ontology' && moduleGroups.length > 0 && (
                                            <div className="nav-module-list" aria-label="业务资料模块">
                                                {moduleGroups.map((group) => {
                                                    const active = group.items.some((child) => isActive(page.url, child.href, true));

                                                    return (
                                                        <Link
                                                            key={group.label}
                                                            href={group.items[0].href}
                                                            className={active ? 'active' : ''}
                                                            aria-current={active ? 'page' : undefined}
                                                        >
                                                            {businessText(group.label)}
                                                        </Link>
                                                    );
                                                })}
                                            </div>
                                        )}
                                        {!isCompact && open && item.key !== 'ontology' && item.children?.length > 0 && (
                                            <div className="nav-sublist">
                                                {item.children.map((group) => (
                                                    <section key={group.label}>
                                                        {item.key !== 'support-library' && <h4>{businessText(group.label)}</h4>}
                                                        {group.items.map((child) => (
                                                            <Link key={child.href} href={child.href} className={isActive(page.url, child.href, true) ? 'active' : ''}>
                                                                <span>{businessText(child.label)}</span>
                                                                {child.new_task_count > 0 && (
                                                                    <b
                                                                        className="nav-child-badge"
                                                                        aria-label={`${businessText(child.label)} ${child.new_task_count} 个新任务`}
                                                                    >
                                                                        {child.new_task_count > 99 ? '99+' : child.new_task_count}
                                                                    </b>
                                                                )}
                                                            </Link>
                                                        ))}
                                                    </section>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    ))}
                </nav>
                <div className="rail-footer">
                    <div className="user-chip" title={auth.user?.name || '当前用户'}>
                        <UserRound size={16} aria-hidden="true" />
                        <div>
                            <strong>{auth.user?.name}</strong>
                            <small>{(auth.roles || []).map((role) => role.label).join('、') || '未分配角色'}</small>
                        </div>
                    </div>
                    <div className="rail-footer-actions">
                        <button className="ghost-button" type="button" title="切换移动版" onClick={() => setForcedMobile(true)}>
                            <span>切换移动版</span>
                        </button>
                        <button className="ghost-button" type="button" title="退出" onClick={logout}>
                            <LogOut size={15} aria-hidden="true" /> <span>退出</span>
                        </button>
                    </div>
                </div>
            </aside>
            <MobileNavigation
                items={mobilePrimary}
                moreItems={mobileSecondary}
                currentUrl={page.url}
                notificationUnreadCount={notificationUnreadCount}
                auth={auth}
                menuOpen={mobileMenuOpen}
                moreActive={secondaryActive}
                onMenuToggle={() => setMobileMenuOpen((current) => !current)}
                onMenuClose={() => setMobileMenuOpen(false)}
                onLogout={logout}
                onDesktop={forcedMobile ? () => { setForcedMobile(false); setMobileMenuOpen(false); } : null}
            />
            <main className={`workspace ${immersive ? 'workspace-immersive' : ''} ${showTopbar ? 'has-topbar' : ''}`} style={immersive && passwordChangeRequired && !hidePasswordReminder ? { gridTemplateRows: `${!hideHeader ? 'auto ' : ''}auto minmax(0, 1fr)` } : undefined}>
                {showTopbar && (
                    <div className="workspace-topbar">
                        <div className="topbar-crumb">
                            <span>{breadcrumbPrimary}</span>
                            {breadcrumbSecondary && breadcrumbSecondary !== breadcrumbPrimary && (
                                <>
                                    <i aria-hidden="true">/</i>
                                    <strong>{breadcrumbSecondary}</strong>
                                </>
                            )}
                        </div>
                        <div className="topbar-actions">
                            <button
                                type="button"
                                className="topbar-search-trigger"
                                aria-label="快捷跳转菜单"
                                onClick={() => setQuickJumpOpen(true)}
                            >
                                <Search size={14} aria-hidden="true" />
                                <span>快捷跳转模块…</span>
                                <kbd>⌘K</kbd>
                            </button>
                            {notificationsNav && notificationUnreadCount > 0 && (
                                <Link
                                    href={notificationsNav.href}
                                    className="topbar-alert-pill"
                                    aria-label={`查看 ${notificationUnreadCount} 条未读提醒`}
                                >
                                    <Bell size={14} aria-hidden="true" />
                                    <span>{notificationUnreadCount > 99 ? '99+' : notificationUnreadCount} 条未读</span>
                                </Link>
                            )}
                        </div>
                    </div>
                )}
                {passwordChangeRequired && !hidePasswordReminder && (
                    <div className="password-reminder" role="status">
                        <span>{auth.user?.is_password_changed === false ? '为保障账号安全，请修改密码。修改完成前将持续提醒。' : '工日簿专用账号'}</span>
                        <Link href={`${auth.settings_url}#password`}>修改密码</Link>
                    </div>
                )}
                {!hideHeader && (
                    <header className="workspace-head">
                        <div>
                            <p>{eyebrow}</p>
                            <h1>{title}</h1>
                        </div>
                    </header>
                )}
                {flash?.status && <div className="notice">{flash.status}</div>}
                <div className={`workspace-content ${aside ? 'workspace-grid' : ''}`}>
                    <section>{children}</section>
                    {aside && <aside className="side-panel">{aside}</aside>}
                </div>
            </main>
            {quickJumpOpen && (
                <QuickJumpDialog
                    sections={navSections}
                    onClose={() => setQuickJumpOpen(false)}
                />
            )}
        </div>
    );
}

function QuickJumpDialog({ sections, onClose }) {
    const [query, setQuery] = useState('');
    const [activeIndex, setActiveIndex] = useState(0);
    const panelRef = useRef(null);
    const inputRef = useRef(null);

    const entries = useMemo(() => {
        const list = [];
        for (const section of sections) {
            for (const item of section.items) {
                const label = businessText(item.label);
                list.push({
                    id: item.href,
                    href: item.href,
                    label,
                    group: section.label,
                    iconKey: item.key,
                });
                for (const childGroup of item.children || []) {
                    for (const child of childGroup.items || []) {
                        const childLabel = businessText(child.label);
                        if (child.href !== item.href) {
                            list.push({
                                id: `${item.key}:${child.href}`,
                                href: child.href,
                                label: `${label} · ${childLabel}`,
                                group: businessText(childGroup.label) || section.label,
                                iconKey: item.key,
                            });
                        }
                    }
                }
            }
        }
        const term = query.trim().toLocaleLowerCase();
        if (!term) return list;
        return list.filter((entry) => `${entry.label} ${entry.group}`.toLocaleLowerCase().includes(term));
    }, [sections, query]);

    useEffect(() => {
        setActiveIndex(0);
    }, [query]);

    useEffect(() => {
        inputRef.current?.focus();
    }, []);

    useEffect(() => {
        function handleKeyDown(event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                onClose();
            } else if (event.key === 'ArrowDown') {
                event.preventDefault();
                setActiveIndex((current) => (entries.length ? (current + 1) % entries.length : 0));
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                setActiveIndex((current) => (entries.length ? (current - 1 + entries.length) % entries.length : 0));
            } else if (event.key === 'Enter' && entries[activeIndex]) {
                event.preventDefault();
                onClose();
                router.visit(entries[activeIndex].href);
            }
        }

        document.addEventListener('keydown', handleKeyDown);
        return () => document.removeEventListener('keydown', handleKeyDown);
    }, [activeIndex, entries, onClose]);

    return (
        <div className="quick-jump-backdrop" onPointerDown={onClose}>
            <section
                ref={panelRef}
                className="quick-jump-panel"
                role="dialog"
                aria-modal="true"
                aria-label="快捷跳转"
                onPointerDown={(event) => event.stopPropagation()}
            >
                <div className="quick-jump-search">
                    <Search size={16} aria-hidden="true" />
                    <input
                        ref={inputRef}
                        type="search"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder="搜索模块或业务资料表…"
                        aria-label="搜索快捷跳转入口"
                    />
                    <button type="button" className="quick-jump-close" aria-label="关闭快捷跳转" onClick={onClose}>
                        <X size={15} />
                    </button>
                </div>
                <div className="quick-jump-list" role="listbox" aria-label="可用模块">
                    {entries.length > 0 ? entries.map((entry, index) => {
                        const Icon = iconFor[entry.iconKey] || LayoutDashboard;
                        return (
                            <button
                                key={entry.id}
                                type="button"
                                role="option"
                                aria-selected={index === activeIndex}
                                className={`quick-jump-item ${index === activeIndex ? 'active' : ''}`}
                                onMouseEnter={() => setActiveIndex(index)}
                                onClick={() => {
                                    onClose();
                                    router.visit(entry.href);
                                }}
                            >
                                <Icon size={15} aria-hidden="true" />
                                <span className="quick-jump-title">{entry.label}</span>
                                <small>{entry.group}</small>
                                <CornerDownLeft size={13} aria-hidden="true" />
                            </button>
                        );
                    }) : (
                        <p className="quick-jump-empty">未找到匹配的业务入口</p>
                    )}
                </div>
            </section>
        </div>
    );
}

function MobileNavigation({
    items,
    moreItems,
    currentUrl,
    notificationUnreadCount,
    auth,
    menuOpen,
    moreActive,
    onMenuToggle,
    onMenuClose,
    onLogout,
    onDesktop,
}) {
    const panelRef = useRef(null);
    useDialogFocus(menuOpen, panelRef);

    return (
        <>
            {menuOpen && (
                <div className="mobile-more-backdrop" onPointerDown={onMenuClose}>
                    <section
                        ref={panelRef}
                        className="mobile-more-panel"
                        role="dialog"
                        aria-modal="true"
                        aria-label="更多业务入口"
                        tabIndex={-1}
                        onPointerDown={(event) => event.stopPropagation()}
                    >
                        <header>
                            <div>
                                <strong>更多业务入口</strong>
                                <span>{auth.user?.name || '当前用户'}</span>
                            </div>
                            <button type="button" className="icon-link" aria-label="关闭更多业务入口" onClick={onMenuClose}>
                                <X size={17} />
                            </button>
                        </header>
                        <nav aria-label="移动端更多导航">
                            {moreItems.map((item) => {
                                const Icon = iconFor[item.key] || LayoutDashboard;
                                const active = isNavItemActive(currentUrl, item);

                                return (
                                    <a key={item.href} href={item.href} className={active ? 'active' : ''} aria-current={active ? 'page' : undefined}>
                                        <Icon size={18} />
                                        <span>{businessText(item.label)}</span>
                                        {item.key === 'notifications' && notificationUnreadCount > 0 && (
                                            <b>{notificationUnreadCount > 99 ? '99+' : notificationUnreadCount}</b>
                                        )}
                                    </a>
                                );
                            })}
                        </nav>
                        {onDesktop && <button type="button" className="mobile-more-logout" onClick={onDesktop}>切回桌面版</button>}
                        <button type="button" className="mobile-more-logout" onClick={onLogout}>
                            <LogOut size={17} /> 退出
                        </button>
                    </section>
                </div>
            )}
            <nav
                className="mobile-nav"
                aria-label="移动端主导航"
                style={{ '--mobile-nav-count': items.length + 1 }}
            >
                {items.map((item) => {
                    const itemLabel = businessText(item.label);
                    const Icon = iconFor[item.key] || LayoutDashboard;
                    const active = isNavItemActive(currentUrl, item);

                    return (
                        <a key={item.href} href={item.href} className={active ? 'active' : ''} aria-current={active ? 'page' : undefined}>
                            <Icon size={19} />
                            <span>{itemLabel}</span>
                            {item.key === 'notifications' && notificationUnreadCount > 0 && (
                                <b aria-label={`${notificationUnreadCount} 条未读通知`}>
                                    {notificationUnreadCount > 99 ? '99+' : notificationUnreadCount}
                                </b>
                            )}
                        </a>
                    );
                })}
                <button
                    type="button"
                    className={moreActive || menuOpen ? 'active' : ''}
                    aria-label="更多业务入口"
                    aria-haspopup="dialog"
                    aria-expanded={menuOpen}
                    onClick={onMenuToggle}
                >
                    <Menu size={19} />
                    <span>更多</span>
                </button>
            </nav>
        </>
    );
}

function isNavItemActive(currentUrl, item) {
    return (item.key === 'visualization' && pathOf(currentUrl) === '/visualization') || isActive(currentUrl, item.href, item.exact === true)
        || (item.children || []).some((group) => group.items.some((child) => isActive(currentUrl, child.href, true)));
}

function isActive(currentUrl, href, exact = false) {
    const current = (currentUrl || '').split('?')[0];
    const path = pathOf(href);

    return exact ? current === path : current === path || current.startsWith(`${path}/`);
}

function pathOf(href) {
    try {
        return new URL(href, window.location.origin).pathname;
    } catch {
        return href;
    }
}
