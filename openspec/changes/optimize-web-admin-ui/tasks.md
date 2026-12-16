## Review
- [x] Confirm prototype direction with the user: retain original dark-blue left sidebar, preserve all table column orders and contents, and keep underlying business logic unchanged.

## Apply
- [x] Upgrade `Layout.jsx` and `app.css` with grouped dark-blue sidebar, distinct icons, desktop compact collapse, topbar context bar, and `⌘K` quick-jump palette while preserving `cockpit` and mobile contracts.
- [x] Refine Dashboard (`Dashboard.jsx` & `app.css`)首屏编排与风险提醒突出展示，保留全部字段与轮询行为。
- [x] Upgrade Ontology (`ProjectSummaryList.jsx`, `app.css`) 顶部工具栏与右侧滑出抽屉样式，保持表字段顺序与表单提交逻辑不变。
- [x] Unify Reimbursements (`reimbursements.css`), Finance Shipments (`finance.css`), and Notifications (`Notifications/Index.jsx`, `app.css`) visual hierarchy while preserving all columns and interactions.
- [x] Add/update Vitest regression tests covering new shell interactions and preserved table/permission contracts, then run focused tests, `npm run test:ui`, `npm run build`, and `composer quality:gate`.
