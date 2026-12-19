## ADDED Requirements

### Requirement: Confirm selected station expenses directly
The mini program SHALL open an editable confirmation draft from the existing station results without automatically requesting another recognition or per-file acknowledgement for completed station originals.

#### Scenario: Confirm existing station details
- **WHEN** the owner chooses station originals or reopens the resulting draft
- **THEN** the station source, saved manual edits, totals and submission action are visible with expandable expenses, and no automatic recognition or submission starts

#### Scenario: Mixed evidence
- **WHEN** a station draft contains unresolved evidence and the owner appends a new file
- **THEN** missing data and actual failures remain actionable, the new file retains its recognition flow and completed station originals are not sent for recognition

#### Scenario: Existing upload path
- **WHEN** a user opens a direct-upload batch or a draft without station metadata
- **THEN** the existing batch review and recognition behavior remains available
