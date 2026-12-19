## ADDED Requirements

### Requirement: Private invoice station
The system SHALL limit station access to the owner with reimbursements.submit when enabled, excluding timebook operators and cashiers, and expose only that owner's counts and totals.
#### Scenario: Other user or restricted role
- **WHEN** another account requests an original or a restricted role opens the station
- **THEN** the server denies access and exposes no private record

### Requirement: Direct upload and preview
The mini program SHALL reserve 1 to 50 PDF, JPEG or PNG files up to 100 MiB each by UUID and upload to signed private staging keys without application cookies or CSRF headers.
#### Scenario: Confirm and retry
- **WHEN** an owner confirms matching size and streamed content type twice
- **THEN** the server retains one original and upload, records its digest, removes staging and queues recognition once after commit
#### Scenario: Invalid content
- **WHEN** the staged content differs in size or MIME
- **THEN** the server refuses confirmation without exposing an original
#### Scenario: Open original
- **WHEN** an owner taps any confirmed card including a failed or archived card
- **THEN** the original opens using the attachment viewer with private no-store and nosniff headers

### Requirement: Recognition and recovery
The system SHALL reuse local, text and visual processing, continue long PDFs, back off on capacity errors, and aggregate category, label, date, amount, count, number and description per file.
#### Scenario: Partial amounts on a multi-invoice PDF
- **WHEN** one or more expenses have no amount after recognition
- **THEN** the station retains every line for correction, marks the original for review and excludes the entire file from monetary totals until complete
#### Scenario: Visual fallback
- **WHEN** local and text recognition miss PDFs of at most 2 MiB
- **THEN** single-page visual recognition handles up to five files per group and unresolved documents proceed to individual processing
#### Scenario: Ambiguous or duplicate evidence
- **WHEN** recognition fails or detects a repeated number or digest
- **THEN** the original remains available for review and duplicates produce non-blocking warnings
#### Scenario: Interrupted work
- **WHEN** processing exceeds 20 minutes without a queued job or an unconfirmed reservation exceeds 24 hours
- **THEN** reconciliation marks interrupted recognition failed and removes abandoned reservations and staging objects where permitted without deleting confirmed originals
#### Scenario: Private storage denies object deletion
- **WHEN** an attempted staging cleanup receives AccessDenied
- **THEN** confirmation and recognition continue, a rate-limited warning records the retention policy, and expired reservations are soft deleted with their object keys retained
#### Scenario: Existing batch operations
- **WHEN** users upload to a traditional batch or reconciliation processes its files
- **THEN** deployed state and upload rate limits remain independent, existing configurable stale thresholds and temporary directory cleanup remain effective

### Requirement: Manual correction
The station SHALL validate revision, configured categories and labels, positive amounts, optional dates and numbers and required summaries for a single PUT or up to 100 lines.
#### Scenario: Complete an uncertain invoice
- **WHEN** the owner saves valid lines on a finished available item
- **THEN** manual lines override recognition, totals refresh, revision increases, status becomes recognized and the upload becomes reviewed
#### Scenario: Concurrent changes
- **WHEN** the revision is stale or the invoice is locked, deleted or processing
- **THEN** the edit returns conflict without overwriting current data
#### Scenario: Retry or delete
- **WHEN** the owner confirms retry of a manually edited available invoice
- **THEN** manual data is cleared and new recognition queued while locked items cannot be retried or soft deleted

### Requirement: Selection and reimbursement lifecycle
The system SHALL create a single viewed batch draft from 1 to 500 eligible originals within the configured expense and byte limits, using manual lines first and preserving original file references.
#### Scenario: Large selection across pages
- **WHEN** the owner selects 500 eligible originals across pages and filters within 500 expense lines and 1 GiB
- **THEN** the mini program keeps the complete selection and total and the owner can create, save and submit one draft with all originals
#### Scenario: Immediate draft creation after uploads
- **WHEN** the owner completes grouped uploads and creates a draft with eligible originals in the same minute
- **THEN** station upload requests count toward the existing upload rate limit separately from draft creation and submission
#### Scenario: Selection over capacity
- **WHEN** a selection would exceed 500 originals
- **THEN** the mini program preserves the existing selection and reports the limit, and an oversized API request is rejected without assigning any original
#### Scenario: Draft contention
- **WHEN** the same invoice is selected twice or referenced outside its assigned draft
- **THEN** only the first assigned draft may use it
#### Scenario: Removal and deletion
- **WHEN** an unsubmitted station file is removed from all rows or its draft is deleted
- **THEN** only that file is released and traditional batch file links remain intact
#### Scenario: Approval and resubmission
- **WHEN** a draft is submitted, withdrawn, rejected, resubmitted or finally approved
- **THEN** used files remain locked to their reimbursement, only the approved version's files are archived with timestamps and all previous versions retain downloads and ZIP integrity

### Requirement: Mini program station experience
The mini program SHALL provide home and reimbursement shortcuts, batch pick mode, grouped and paginated status tabs, category and month filters, counts, direct preview and a multi-line editor matching the expense sheet.
#### Scenario: Select and submit for review
- **WHEN** the owner selects eligible cards and taps 批量报销
- **THEN** the floating total matches the selection and the existing draft form opens without submitting
#### Scenario: Preview while editing
- **WHEN** the owner views an original during editing and returns
- **THEN** unsaved fields remain and the preview does not toggle selection
#### Scenario: Background or account change
- **WHEN** the page hides or unloads or the account changes
- **THEN** four-second polling stops and an account change also cancels uploads and clears personal data
