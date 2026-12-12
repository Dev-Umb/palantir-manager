## ADDED Requirements

### Requirement: Private withdrawal draft
An initiator withdrawal SHALL atomically create one private editable draft linked to the withdrawn version, retaining the original record and files.

#### Scenario: Withdraw, retry and edit
- **WHEN** an initiator withdraws a pending version, edits its draft and repeats the withdrawal
- **THEN** the same draft retains the edits and original expense and attachment references, other viewers cannot access it, and successful resubmission consumes it and starts a new version

#### Scenario: Failed withdrawal
- **WHEN** an unauthorized or completed withdrawal is attempted
- **THEN** no draft is created

### Requirement: Completed mini program approvals
The administrator reimbursement inbox SHALL offer read-only history for assigned approved and rejected versions separately from actionable pending approvals.

#### Scenario: View completed versions
- **WHEN** an administrator switches to completed approvals
- **THEN** the server filters before pagination, includes historical assigned versions and excludes unrelated, pending and withdrawn versions, while details retain decisions and files without action controls

#### Scenario: Return to pending
- **WHEN** the administrator returns to pending or a non-administrator requests history
- **THEN** the pending list retains existing counts and eligibility, and non-administrators cannot query the inbox

### Requirement: One web reimbursement entry
The Web navigation SHALL provide a single reimbursement entry and a common list for application and authorized OA views, preserving old links and server scopes.

#### Scenario: Switching views
- **WHEN** an authorized OA viewer opens either legacy URL
- **THEN** the viewer can switch between personal, CC and assigned records and access all records and configuration only with the corresponding permissions

#### Scenario: Ordinary user
- **WHEN** an ordinary applicant visits the merged entry or an old OA URL
- **THEN** only personal and CC scopes are offered, with existing authorized submission, draft, notice and withdrawal actions

### Requirement: Visible web reimbursement actions
The Web detail SHALL keep authorized actions visible while reading expenses and distinguish returning an application from withdrawing one's own application.

#### Scenario: Current Web approver
- **WHEN** an eligible reviewer opens a pending version
- **THEN** the reviewer can approve or return it to the applicant with a required reason and cannot withdraw another person's application

#### Scenario: Initiator and read-only viewers
- **WHEN** the initiator opens their latest pending version
- **THEN** withdrawal requires confirmation, respects the server response and retains the existing resubmission path, while read-only viewers receive no new actions

### Requirement: Finance submission CC
The system SHALL snapshot eligible finance users at each new submission and grant them the existing CC access to that version with one submission notice per recipient.

#### Scenario: New or resubmitted version
- **WHEN** a version is submitted with or without manual CC
- **THEN** active finance users receive submission CC once even when also selected, with no automatic approval, rejection or node notice from this rule, and existing configured and additional CC triggers remain unchanged

#### Scenario: Restricted recipients and historical versions
- **WHEN** finance membership changes or includes deleted, timebook or cashier accounts
- **THEN** old versions retain their recipients, new submissions exclude those restricted accounts from finance CC, cashiers retain final approval only, and an empty eligible list does not block submission
