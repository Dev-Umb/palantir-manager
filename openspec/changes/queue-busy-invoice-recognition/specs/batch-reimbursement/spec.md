## ADDED Requirements

### Requirement: Standard lodging documents and provider capacity
The system SHALL recognize unambiguous standard lodging invoices locally using the established allowance rules, preserve the original amount, and defer work while the recognition provider reports temporary capacity exhaustion.
#### Scenario: Standard lodging invoice
- **WHEN** a standard single invoice identifies a lodging fee and a supported unambiguous stay quantity
- **THEN** retain the original total and autofill the existing daily allowance locally
#### Scenario: Capacity exhausted
- **WHEN** a text group, image group or individual request encounters temporary provider capacity exhaustion
- **THEN** preserve completed files and progress and queue unfinished work with a delay independent of ordinary failure attempts
#### Scenario: Recover an existing draft
- **WHEN** selected failed originals are recovered after a user has edited the draft
- **THEN** apply results only to untouched linked placeholders and preserve explicit reviews, edits and submission status

#### Scenario: Standard electronic toll receipt
- **WHEN** a supported single-charge toll receipt has an explicit issue date and matching line and total amounts
- **THEN** extract it locally and keep ambiguous or mixed-charge documents on the existing fallback path

#### Scenario: Local QR verification for scanned invoices
- **WHEN** a scanned page has exactly one supported invoice QR code and one recognized invoice with the same original amount and issue date
- **THEN** use the QR invoice number, keep the original amount and category, and flag conflicting evidence for review without overwriting it
