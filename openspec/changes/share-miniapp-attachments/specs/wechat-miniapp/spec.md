## ADDED Requirements

### Requirement: Forward an individual attachment from the mini program
The mini program SHALL allow a user to forward a single accessible contract or reimbursement attachment through WeChat while retaining direct preview and the existing access rules.

#### Scenario: Preview without sending
- **WHEN** a user previews a document or image, including a local receipt
- **THEN** the corresponding native viewer offers its menu and no file is sent automatically

#### Scenario: Share the selected file
- **WHEN** a user chooses to share one attachment among several
- **THEN** WeChat receives only that local file with a safe, recognizable name for the user to choose the recipient, without sharing a page or a server URL

#### Scenario: Authorization or session changes
- **WHEN** access is denied or the session changes during file preparation
- **THEN** no stale file reaches a viewer or share dialog and app-owned copies are cleaned up on session clear

#### Scenario: Cancellation and unavailability
- **WHEN** the user cancels sharing or WeChat cannot share the file
- **THEN** cancellation is quiet, other failures are explained, and preview, reimbursement downloads, ZIP export and draft contents remain available
