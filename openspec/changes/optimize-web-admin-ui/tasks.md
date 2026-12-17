## Review
- [x] Confirm prototype direction with the user: retain original dark-blue left sidebar, preserve all table column orders and contents, and keep underlying business logic unchanged.
- [x] Confirm Phase 2 boundaries with the user: hide & close Web `/quotations` entry while preserving historical archives, unify remaining admin modules & Production Workbench sidebar to the dark-blue/steel-blue system, and rebuild all 3 Vite bundles.

## Apply
- [x] Upgrade `Layout.jsx` and `app.css` with grouped dark-blue sidebar, distinct icons, desktop compact collapse, topbar context bar, and `⌘K` quick-jump palette while preserving `cockpit` and mobile contracts.
- [x] Refine Dashboard (`Dashboard.jsx` & `app.css`)首屏编排与风险提醒突出展示，保留全部字段与轮询行为。
- [x] Upgrade Ontology (`ProjectSummaryList.jsx`, `app.css`) 顶部工具栏与右侧滑出抽屉样式，保持表字段顺序与表单提交逻辑不变。
- [x] Unify Reimbursements (`reimbursements.css`), Finance Shipments (`finance.css`), and Notifications (`Notifications/Index.jsx`, `app.css`) visual hierarchy while preserving all columns and interactions.
- [x] Close Web `/quotations` entry by default via `config/quotation.php`, `EnsureQuotationAccess.php`, and `HandleInertiaRequests.php` while preserving `quotation_archives` and Miniapp/AI quotation features, and update backend contract tests.
- [x] Refine `Layout.jsx` ProcurementHub return grouping, unify remaining modules (`WebsiteInquiries`, `Timebook`, `SupportLibrary`, `SteelGirderProjects/Demos`, `Rbac`, `Settings`, `Visualization`, `Quotations`, and `ProductionWorkbench` screen-only dark-blue/steel-blue theme).
- [x] Run PHPUnit, Pint, Vitest, OpenSpec validation, rebuild all 3 Vite bundles (`build`, `inquiries-build`, `quotation-build`), verify locally in browser, commit, push, and deploy all 3 bundles cleanly.
