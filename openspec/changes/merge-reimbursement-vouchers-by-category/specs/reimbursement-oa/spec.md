## ADDED Requirements

### Requirement: Versioned voucher PDF per expense category
The system SHALL prepare one private PDF per category containing originals after a new reimbursement version commits. It MUST retain all source records and existing totals, approval rules and notices.

#### Scenario: Ordered mixed inputs
- **WHEN** submitted expenses contain multi-page PDFs and JPEG or PNG photos
- **THEN** each category PDF contains all pages in expense and attachment order with each image as one correctly oriented page, including categories with a single original

#### Scenario: A PDF form conflicts with another document
- **WHEN** every source is readable but a multi-document merge fails with PDF forms in the group
- **THEN** the merger may retry once with each form page rendered as displayed, including visible non-printing fields, preserving page order and verifying the complete page count. Individual originals remain unchanged and a failed retry never publishes partial pages.

#### Scenario: Shared and missing originals
- **WHEN** the same upload is referenced by multiple expenses
- **THEN** it appears once in each applicable category, with no additional expense, no file borrowed from another category and no PDF for an empty group

#### Scenario: Categorization and corrections
- **WHEN** an expense has an explicit category, a recognized description or ambiguous text
- **THEN** explicit corrections take precedence, existing summary rules apply otherwise and ambiguous items stay under 其他费用

#### Scenario: Submission replay and revisions
- **WHEN** a submission is rolled back, retried, withdrawn or resubmitted
- **THEN** no job survives rollback, a replay produces no duplicate output and each new version has its own source and output set

#### Scenario: Interrupted or failed conversion
- **WHEN** an input cannot be verified or merged, or storage fails
- **THEN** no partial file is served, retries are bounded, failed categories retain original access and other categories and approval decisions proceed independently

### Requirement: Protected mini program and Web voucher previews and downloads
Reimbursement owners and assigned administrator approvers SHALL be able to preview or download each ready PDF from the corresponding summary row on both the WeChat mini program and Web, and independently access individual originals.

#### Scenario: Web approval detail
- **WHEN** an assigned administrator views a version with category PDFs in the Web application
- **THEN** the original expense section shows category totals, counts, preview and download controls, original fields and individual file actions under each category, while retaining the originals ZIP, decision area, progress, version selection and CC information

#### Scenario: Pending and completed approvals
- **WHEN** an assigned administrator opens a pending or completed approval
- **THEN** each available group displays the original count, progress or page count, ready file actions and expandable expense originals, and completed details stay read-only

#### Scenario: Background update
- **WHEN** a file completes while the page is visible
- **THEN** status updates without clearing the approval note or toggling expanded groups, and hiding the page or changing accounts prevents stale updates or file actions

#### Scenario: Web read-only recipients and administrators
- **WHEN** someone with access to a submitted version's originals opens the Web detail as an actual CC recipient of that version or as an admin with reimbursement management permission
- **THEN** the existing category summary, status updates, inline previews and downloads serve the same version PDFs, retain individual originals and ZIP, and confer no approval, withdrawal or draft access
- **AND** ordinary JSON and mini program detail responses keep their previous audience

#### Scenario: Version-specific CC access
- **WHEN** a CC trigger has not fired, a grant is revoked, or a recipient was copied on a different version only
- **THEN** the CC relationship does not authorize metadata, previews or downloads and other independently valid permissions remain unchanged

#### Scenario: Access denied or mismatched
- **WHEN** a user lacks access to that version or has none of the eligible roles or grants, has a restricted cashier or timebook role, or requests an output under a different version
- **THEN** protected metadata and file content are unavailable and no private object keys are exposed

#### Scenario: Personal reimbursement details
- **WHEN** a submitter opens their own pending, completed, rejected or withdrawn version in My reimbursements on Web or the mini program
- **THEN** the same category PDFs, previews, downloads, generation states, original files and ZIP are available without a second merge, while withdrawal, draft editing and resubmission remain available when allowed and viewing grants no decision power

#### Scenario: View boundaries
- **WHEN** an applicant requests another person's files without authorization, opens another submitted version or loses access while waiting for a PDF
- **THEN** no foreign or stale voucher data can be used and ordinary list and non-opt-in JSON responses remain unchanged

#### Scenario: Legacy views
- **WHEN** a user views an old version without generated PDFs or an older client
- **THEN** the original item details, individual preview and download, full originals list, ZIP and decision boundaries remain unchanged

### Requirement: Private draft voucher review before submission
The owner SHALL be able to preview and download category PDFs for a saved reimbursement draft on Web and WeChat before submission. The system MUST keep these temporary outputs separate from submitted versions and original attachments.

#### Scenario: Saved personal draft
- **WHEN** the owner opens a saved manual, batch, invoice-station, withdrawal or resubmission draft or finishes saving edits
- **THEN** each nonempty category is prepared asynchronously using submission grouping and original order, without creating an approval, changing manual review or blocking editing and submission

#### Scenario: One summary per draft
- **WHEN** a saved draft has category PDFs
- **THEN** each category in the expense summary shows its PDF actions even when collapsed, without a second group of voucher cards, while preserving category amounts, detail expansion and nonstandard filtering. Pending review originals remain accessible without counting them as reviewed expenses.

#### Scenario: Edits and concurrent responses
- **WHEN** edits are unsaved, a save conflicts, the account changes, or the client receives a stale result
- **THEN** the client discards stale actions and the server rejects old revisions, other owners, restricted roles, mismatched files and deleted, submitted or invalidated drafts

#### Scenario: Reuse, invalidation and expiry
- **WHEN** an unchanged category is requested again or the originals or their order change
- **THEN** reuse the matching verified content, replace changed categories only, discard obsolete worker results and expire private temporary files without deleting any originals

#### Scenario: Draft conversion failure
- **WHEN** one category cannot be fully verified or merged
- **THEN** report the problem for that category and keep other categories, individual originals and the existing approval submission rules usable

### Requirement: Rejected version backfill
The system SHALL backfill missing category PDFs for previously rejected reimbursement versions using only their submitted snapshots and the existing protected version workflow.

#### Scenario: Review and replay
- **WHEN** an operator previews the backfill and then applies it one or more times
- **THEN** the preview writes nothing and execution queues only missing nonempty categories on rejected versions without overwriting existing outputs or touching other statuses, decisions, originals, amounts, notifications or resubmissions

#### Scenario: Older pending version is rejected later
- **WHEN** an older unprocessed version is subsequently rejected
- **THEN** missing category PDFs become available under the same version-specific access rules as other submitted PDFs
