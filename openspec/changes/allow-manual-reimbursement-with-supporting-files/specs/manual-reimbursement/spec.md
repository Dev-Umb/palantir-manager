## ADDED Requirements
### Requirement: Submit manual applications with supporting documents
The mini program SHALL accept a manual reimbursement with a positive declared total, an application note and at least one owned uploaded file, without requiring a title, per-item explanation, invoice date, matching attachment per expense, or agreement between declared amounts and document contents. It SHALL retain the submitted details and files.

#### Scenario: Multi-page supporting files
- **WHEN** six uploaded PDFs support several manually entered expenses totaling CNY 13501, with no invoice dates and all files attached to the first expense
- **THEN** the request enters approval with the declared amounts, application note and all six files

#### Scenario: No amount supplied
- **WHEN** only a note and a supporting file are provided
- **THEN** submission is rejected and no approval record is created

#### Scenario: File access
- **WHEN** an applicant references another user's private upload
- **THEN** submission is denied
