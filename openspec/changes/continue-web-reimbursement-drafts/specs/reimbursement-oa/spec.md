## ADDED Requirements

### Requirement: Continue private drafts in the Web editor
Web SHALL allow a permitted owner to open, save and submit an existing draft including recognized drafts, with original expense fields and private attachments intact.

#### Scenario: Continue from list or detail
- **WHEN** an owner opens an existing recognized draft in the editor
- **THEN** it is marked viewed without changing the revision and the owner can edit expenses, dates and categories, preview original files, review issues and confirm submission of that same draft

#### Scenario: Invalid ownership or revision
- **WHEN** another user opens a private draft or a stale revision is saved, deleted or submitted
- **THEN** the server rejects the request and the current saved draft remains intact

#### Scenario: Recognized submission
- **WHEN** a recognized draft has unresolved original files or missing mandatory line data
- **THEN** manual submission cannot bypass review and the owner can correct the draft before confirming it

### Requirement: Web single-file expenses
Web SHALL support single-file upload against an expense, preserve long descriptions and original references and match manual submission rules across clients.

#### Scenario: Manual submission with supporting files
- **WHEN** an owner supplies a note, a valid positive amount and an attachment across the application
- **THEN** the form accepts optional title, descriptions and dates, keeps attachments on their own lines and does not invoke recognition on upload

#### Scenario: Retry and history
- **WHEN** a save conflicts or a submission response is lost
- **THEN** input survives and a submission retry reuses the same version and idempotency key

### Requirement: Assigned Web approvals
Administrators SHALL be able to open actionable and completed assigned approval versions separately from existing scopes.

#### Scenario: Historical approval
- **WHEN** an administrator opens completed approvals
- **THEN** assigned historical approved and rejected versions are visible without new approval actions and the pending view retains its current-node filter

#### Scenario: Other viewer
- **WHEN** a non-administrator opens reimbursements
- **THEN** the new administrator lists are unavailable and existing personal and authorized scopes remain available
