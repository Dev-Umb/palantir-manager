## ADDED Requirements

### Requirement: Recognize a single-trip highway toll summary once
The shared reimbursement recognizer SHALL treat a single-trip 收费公路通行费电子票据汇总单 indexed by ticket as one editable 高速过路费 receipt linked to the original. It SHALL use the matching transaction and tax-inclusive totals once and preserve the legible summary identifier and passage date without asserting payment or invoice issuance dates.

#### Scenario: Multiple component tickets for one trip
- **WHEN** the document lists several split amounts or tax rates for one transaction
- **THEN** one expense references the summary number and the full amount, with neither individual ticket charges nor tax added separately

#### Scenario: Uncertain or conflicting totals
- **WHEN** the summary totals are unreadable or disagree
- **THEN** the original remains available for review and the recognizer does not autofill a positive amount from a split, a tax field or one conflicting figure

#### Scenario: Other originals
- **WHEN** an image does not match the supported layout or local OCR is unavailable
- **THEN** the existing visual path remains available and independent receipts and ordinary toll invoices retain their existing handling
