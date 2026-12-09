## ADDED Requirements

### Requirement: Confirmed mixed-file batch
The system SHALL accept bounded groups of upload reservations and confirmations, preserve per-file results across retries and hand off only a fully confirmed batch.
#### Scenario: Partial confirmation
- **WHEN** a group contains a missing object
- **THEN** successful siblings stay confirmed and the owner can retry outstanding files before starting recognition

### Requirement: Tiered invoice extraction
The system SHALL extract only unambiguous standard invoices locally, process bounded text bundles using document-local identifiers and route unreadable or inconsistent results to visual extraction. Local rendering slots SHALL be released before model requests.
#### Scenario: Mixed originals
- **WHEN** a batch contains a standard electronic invoice, a text receipt and a scanned image
- **THEN** the corresponding routes preserve original identity, existing financial rules and uncertain amounts for review

### Requirement: Review every original
Every confirmed PDF, JPEG and PNG SHALL remain accessible in an owner draft, including failed or non-evidence images. Reviewers SHALL be able to preview and correct exceptional entries first. Completed attachments SHALL use existing recognition results when opening the draft.
#### Scenario: Finalize and review
- **WHEN** the last recognition task completes
- **THEN** all originals belong to the appropriate drafts, the existing opt-in owner notification targets the trial mini program, and only explicit user action can submit
