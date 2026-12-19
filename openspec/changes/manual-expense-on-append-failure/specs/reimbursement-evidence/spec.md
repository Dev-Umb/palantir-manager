## ADDED Requirements

### Requirement: Offer a manual expense on unsuccessful append recognition
The mini program SHALL open an expense editor for each newly appended batch draft PDF or image that uploaded successfully but failed to produce a usable expense, preserving the original and all unrelated edits.

#### Scenario: A nonstandard receipt has no reliable amount
- **WHEN** recognition fails, returns no expenses, or returns only incomplete candidates
- **THEN** the editor identifies the original, allows preview, category, amount, description and an optional date, and leaves uncertain amounts blank

#### Scenario: Confirm a manual expense
- **WHEN** the owner explicitly saves and confirms a valid entry
- **THEN** the existing placeholder becomes one expense, the draft is saved before that original is marked reviewed, and the totals and categories update without submission or duplicate charges

#### Scenario: Defer or retry
- **WHEN** the owner defers entry or saving or confirmation fails
- **THEN** the original remains actionable, no success is claimed, and retrying does not duplicate the expense

#### Scenario: Concurrent results
- **WHEN** multiple appends finish during editing, after removal, or after the owner changes
- **THEN** unresolved active originals are offered individually without replacing current input, reopening deferred dialogs, or affecting removed originals or another owner

#### Scenario: Existing behavior
- **WHEN** an upload fails, an original is already represented, recognition succeeds without a date, a duplicate is flagged, or a manual reimbursement receives a file
- **THEN** existing upload retry, edit, automatic recognition, duplicate review and manual reimbursement behavior remain available without a spurious new expense

### Requirement: Batch review respects current capacity
The mini program SHALL allow manual entry and attachment append in editable batch drafts beyond fifty expenses up to the existing batch capacity.

#### Scenario: Large draft
- **WHEN** an owner adds an expense or appends a file with room remaining in a draft of at least fifty expenses
- **THEN** the added item is editable and independent of earlier rows, and canceling an empty manual addition leaves no extra expense

#### Scenario: Actual limit reached
- **WHEN** the next append would exceed five hundred expenses, five hundred originals or one GiB of attachments
- **THEN** the limit is explained and no existing expense is reused or overwritten
