## ADDED Requirements

### Requirement: Grouped dark-blue navigation shell with quick jump
The Web admin layout SHALL retain the dark-blue desktop sidebar aesthetic while organizing visible navigation items into clear domain groups with distinct icons, placing system management entries at the bottom of the rail, and providing a desktop compact collapse control and keyboard-accessible quick-jump palette without altering backend permissions or mobile/cockpit contracts.

#### Scenario: Grouped navigation and system section placement
- **WHEN** an authenticated user renders any standard Web admin page with visible business and system navigation entries
- **THEN** the desktop sidebar renders grouped navigation sections with distinct icons, places `rbac` and `settings` in the bottom system section, preserves every visible route href, active state and unread badge, and keeps mobile navigation and `cockpit` collapse behavior unchanged

#### Scenario: Compact sidebar toggle and quick-jump palette
- **WHEN** a user toggles desktop compact sidebar mode or opens the quick-jump palette via the topbar trigger or `Cmd/Ctrl+K`
- **THEN** the sidebar smoothly collapses/expands independently of the `cockpit` collapse button, and the palette filters only the user's currently visible navigation entries and closes on `Escape`

### Requirement: Unified cross-module visual hierarchy with preserved table schemas
The Web admin core workspaces (Dashboard, Ontology objects, Reimbursements, Finance Shipments, and Notifications) SHALL share a consistent steel-blue surface, typography, tabular-number and semantic status badge system while strictly preserving all underlying business logic, API contracts, filters, and exact table column order and cell contents.

#### Scenario: Dashboard primary layout and risk visibility
- **WHEN** a user views the Company Operations Dashboard with KPIs, amount summaries, reminders, charts and recent projects
- **THEN** reminders are surfaced prominently alongside primary metrics while all KPI values, coverage footnotes, 15-second polling, salesperson amount columns and recent project columns remain intact

#### Scenario: Ontology drawer presentation and locked table columns
- **WHEN** a user opens record detail, create or edit views in the Ontology workspace
- **THEN** the dialog renders as a right-side slide-over drawer preserving `role="dialog"`, existing form submission and focus behavior, and both ProjectSummaryList and ObjectGrid preserve exact column order, formatting and subtotals

#### Scenario: Consistent Reimbursements, Finance Shipments and Notifications styling
- **WHEN** a user works across Reimbursements, Finance Shipments and Notifications
- **THEN** Reimbursements retains all existing tabs, filters, actions and 7 table columns with a compact unified toolbar; Finance Shipments adopts the unified steel-blue visual tokens while retaining all salesperson navigation, inline rename, association editing and 6 table columns; Notifications renders semantic status pills for unread, read and resolved items while preserving all 6 table columns
