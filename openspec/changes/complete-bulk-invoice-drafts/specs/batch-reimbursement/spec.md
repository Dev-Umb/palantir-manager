## ADDED Requirements

### Requirement: Whole batch handoff
The mini program SHALL wait for confirmation of every selected upload, acknowledge a durable server-side handoff and allow the owner to exit while recognition continues.
#### Scenario: Interrupted upload
- **WHEN** some selected files have not been confirmed
- **THEN** the user may retry the outstanding files and no completion acknowledgement is shown

### Requirement: Bounded bulk recognition
The system SHALL combine small single-page PDFs from the same batch into bounded recognition requests, preserve file-local source references, and recover individual files independently.
#### Scenario: Combined recognition is unavailable
- **WHEN** rendering or a combined model response fails
- **THEN** individual recognition continues without requesting new uploads or duplicating expenses

### Requirement: Retain confirmed PDFs for review
The system SHALL include every confirmed PDF from a started batch in an owner-only draft, even when all pages are skipped, recognition fails, or retries expire. This supersedes the earlier re-upload instruction.
#### Scenario: Missing result
- **WHEN** the batch completes with an unreadable PDF
- **THEN** its original attachment and filename appear with a blank amount for manual review and subsequent explicit submission
#### Scenario: Historical omission
- **WHEN** reconciliation finds a completed batch with an omitted confirmed PDF
- **THEN** it creates a supplemental draft once without changing existing or deleted drafts

### Requirement: Owner draft completion message
The system SHALL use one accepted WeChat subscription per batch to notify the owner after all resulting drafts are committed and open the trial mini program draft list.
#### Scenario: Multiple drafts or retry
- **WHEN** a batch produces several drafts or finish is repeated
- **THEN** at most one external completion message is sent and no approval is started
#### Scenario: Subscription unavailable
- **WHEN** the owner cannot receive a WeChat message
- **THEN** recognition and owner-only in-app draft notifications remain available
