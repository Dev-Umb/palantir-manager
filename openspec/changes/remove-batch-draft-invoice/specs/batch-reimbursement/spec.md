## ADDED Requirements

### Requirement: Remove an original from a batch draft
The mini program SHALL let the owner remove a selected uploaded original from an unsubmitted batch draft, including failed, nonstandard and station originals, with confirmation by file name, expense count and deducted amount.

#### Scenario: One original spans multiple expenses
- **WHEN** the owner confirms removal of one PDF
- **THEN** all expenses sourced from that upload and all its attachment references disappear, totals are recomputed, and other uploads including same-named files and their edits survive saving, reopening and submission

#### Scenario: An expense has supporting evidence
- **WHEN** the selected file only supplements another expense
- **THEN** its attachment is detached without deducting that expense, and removing the source instead keeps other attachments available for review without carrying over its amount

#### Scenario: Last expense
- **WHEN** removal would leave no expenses
- **THEN** the system requires separate explicit confirmation to delete the entire draft, and cancellation leaves it intact

#### Scenario: Cancellation or invalid state
- **WHEN** the owner cancels, the revision conflicts, or the session, owner or submission state changes
- **THEN** no new deletion may overwrite the saved draft and failure must not be presented as success

### Requirement: Keep originals and count only outstanding references
The system SHALL retain original files and historical batch attribution while counting only outstanding originals still linked to active draft items and preserving unassigned failures.

#### Scenario: Removing an unreadable original
- **WHEN** a failed original is removed and remaining expenses are saved
- **THEN** draft, workspace and batch review counts omit that original, retries do not recreate it, and the remaining expenses can be submitted after review

#### Scenario: Station original
- **WHEN** the last reference to an unsubmitted station original is removed
- **THEN** that original returns to the owner's available invoices and other selected originals stay assigned
