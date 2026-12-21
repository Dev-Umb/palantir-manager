## 1. Design
- [x] 1.1 Inspect existing summary, version, original access and approval contracts and check an interactive four-state prototype.
- [x] 1.2 Review scope, permission boundaries and implementation design and validate OpenSpec strictly before implementation.
- [x] 1.3 Review the expanded Web scope against a desktop and narrow-screen prototype before Web implementation.

## 2. Implementation
- [x] 2.1 Record and enqueue version-scoped category outputs on submission, with idempotent handling and recovery.
- [x] 2.2 Generate verified private PDFs with ordered, deduplicated PDF pages and image conversion.
- [x] 2.3 Protect status and file access by administrator role, assignment and version.
- [x] 2.4 Add mini program summary actions and status refresh while retaining originals and decisions.
- [x] 2.5 Surface the same protected PDFs in Web approval details and retain item actions and approval controls.

## 3. Verification
- [x] 3.1 Test grouping, real mixed-file processing, invalid inputs, authorization, replay and version isolation.
- [x] 3.2 Test mini program actions, refresh lifetime, preserved approval controls, originals, ZIP and legacy views.
- [x] 3.3 Check formatting, mini program compilation, strict OpenSpec validation and the full local quality gate.
- [x] 3.4 Verify Web assignment and detail props, group rendering, status refresh, preview, download and legacy behavior.

## 4. Applicant access
- [x] 4.1 Review the Web and mini program owner prototypes and map preserved actions.
- [x] 4.2 Authorize owners on existing version-scoped detail, status and file endpoints.
- [x] 4.3 Present the same grouped PDFs in both personal details without granting approval actions.
- [x] 4.4 Cover ownership, cross-version denial, download, refresh and withdrawal with regression tests.

## 5. Draft and rejected versions
- [x] 5.1 Review a responsive prototype, draft lifecycle, history scope and original preservation.
- [x] 5.2 Isolate temporary draft outputs, verify current ownership, sources, revision, ordering, cleanup and failed jobs.
- [x] 5.3 Implement a dry-run and repeatable rejected-only backfill and handle future rejection of legacy versions.
- [x] 5.4 Enable owner preview and download on Web and WeChat, retaining editing, review and submission.
- [x] 5.5 Test both clients, protected files, stale requests, rejected history, real mixed originals and quality checks.

## 6. Web read-only access
- [x] 6.1 Reuse the Web category summary for actual CC recipients and reimbursement administrators with existing access to originals.
- [x] 6.2 Check detail, status, preview, download, original and decision boundaries, including revoked and cross-version grants, restricted users and unchanged mini program detail responses.
