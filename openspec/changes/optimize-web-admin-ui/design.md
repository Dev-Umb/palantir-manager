## Design Decisions

1. **受控关闭 Web `/quotations` 入口，隔离保护历史数据与小程序/AI 报价**
   - 遵循本仓库 `config/quotation.php` 与 `EnsureExcelQuotationEnabled` 既有开关范式，新增 `quotation.web_enabled`（环境变量 `QUOTATION_WEB_ENABLED`，默认 `false`）。
   - `HandleInertiaRequests` 仅在 `config('quotation.web_enabled') === true && QuotationAccess::allows($request->user())` 时将 `quotations` 导航项设为 `visible: true`，因此默认态下左侧导航、移动端导航与 `⌘K` 快捷跳转均不显示「参考报价」。
   - `EnsureQuotationAccess` 在校验角色权限之前先执行 `abort_unless(config('quotation.web_enabled') === true, 404)`，确保 `/quotations` 及全部子路由返回 404；不改动 `QuotationAccess::allows()`、不改动 `quotation_archives` 数据表与模型、不改动小程序 `routes/excel_quotation.php` 与 AI `AiQuotationController`。
   - 仍同步重新编译并部署 `public/quotation-build`、`public/inquiries-build` 与 `public/build` 全部 3 套 Vite 产物，确保无任何残留旧版 `Layout.jsx` 产物。

2. **深蓝侧栏与全站统一钢蓝设计语言（含独立子工作台）**
   - 主后台左侧栏继续使用 `#17212d` 深蓝背景、`#223043` 用户卡底色及 `#2d6f99` + `#8ec5e6` 选中态；招采信息中心子导航中 `workspace`（「返回工作台」）配置独立返回图标与清晰分组，避免落入「其他入口」。
   - 保留 `cockpit` 模式下的 `.cockpit-rail-tab`（`aria-label="折叠菜单" / "展开菜单"`）与 `presentation` 自动折叠逻辑；普通页面提供独立的侧栏紧凑收起按钮（`aria-label="收起侧栏" / "展开侧栏"`）及 `⌘K` 快捷跳转弹窗，互不干扰。
   - 剩余模块全面对齐钢蓝 `#246b95` 与统一圆角/边框/阴影/等宽数字体系：官网咨询（`inbox.css` + 面包屑归属）、工日簿（`timebook.css`）、钢箱梁工作台支架检索（`support-library.css`）与演示发布（`demos.css`）、用户与权限及用户设置（`app.css`）、可视化大盘条形图标签排版（`visualization.css`）与参考报价壳子样式（`quotation.css`）。
   - 生产管理工作台（`ProductionWorkbench.css` 与 `resources/production-workbench/workbench.html` 仅屏幕样式层）同步收敛为深蓝侧栏 `#17212d` + 钢蓝主色 `#246b95`，严格保持 `@media print` 打印原表与 Excel 导出逻辑零改动。

3. **严格保持原有表格字段顺序与内容**
   - 经营大盘的「公司与业务员金额汇总」5 列与「最近项目」6 列保持原样。
   - 业务资料的 `ProjectSummaryList`（摘要表）和 `ObjectGrid`（完整表格）字段顺序、显示格式、权限禁用逻辑与小计保持原样；`Modal` 通过样式升级为右侧滑出抽屉（保留 `role="dialog"`、`modal-body` 及全部键盘焦点管理与表单提交流程）。
   - 报销与审批 7 列表、财务工作台 6 列表、通知中心 6 列表、工日簿明细/汇总表及生产管理工作台全部台账与进度表列顺序和内容保持原样。
