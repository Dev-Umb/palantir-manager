## ADDED Requirements
### Requirement: Optional evidence dates and a single batch draft
The system SHALL retain each uploaded original in one editable draft per batch. Draft editing and submission SHALL support 500 expense rows and 1 GiB of distinct originals, with the existing intake limits of 300 originals and 1 GiB. ZIP generation SHALL retain its 200 MiB limit and direct the owner to download individual originals above that limit.

#### Scenario: Invoice or payment date is unreadable
- **WHEN** the amount and eligible expense are clear but an invoice or payment date is invalid, missing or ambiguous
- **THEN** the date may be empty and a date-only issue does not require review. A valid single-invoice text header can correct its invoice date. Conflicting invoice numbers, uncertain amounts, eligibility and lodging duration affecting the allowance still require review.

#### Scenario: Finalization runs again
- **WHEN** a batch with mixed expense categories or more than 50 rows is finalized or receives additional eligible originals during reconciliation
- **THEN** the system groups new rows by expense category in the same active draft, preserves existing edits and revision checks, and never duplicates already assigned originals. Unreadable originals remain available for manual review.
