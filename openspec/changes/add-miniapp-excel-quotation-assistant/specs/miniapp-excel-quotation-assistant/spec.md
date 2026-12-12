## ADDED Requirements

### Requirement: Independent private sessions
The system SHALL expose excelQuotationEnabled only when the default-on switch and QuotationAccess allow access, require authentication and enforce ownership across list, create, snapshot, template, messages, fill-plan, generate and download.

#### Scenario: Separate visibility
- **WHEN** a business user opens the miniapp with general AI disabled
- **THEN** both quotation entries are available and general AI remains hidden

#### Scenario: Access denied
- **WHEN** the switch is off, a role is excluded or a file belongs to another session
- **THEN** requests fail with 404 when disabled, 403 for a disallowed role and 403 or 404 for foreign resources

### Requirement: Verified workbook lifecycle
The system SHALL accept only xlsx or xls up to 20 MiB and text, limit ZIP expansion to 100 MiB and 2000 entries, and use private verified storage for the original and each output.

#### Scenario: Inspect an old or modern workbook
- **WHEN** an eligible template arrives
- **THEN** only legacy input is converted with isolated headless soffice, and sheets, merged headers, colors, quantities, units, large items, summaries, formulas and format fingerprints are inspected

#### Scenario: Calculate and generate
- **WHEN** a user confirms a reviewed plan
- **THEN** Decimal HALF_UP line values sum to the displayed total, only bound numeric cells are filled, existing formulas are protected and output is withheld on sheet, merge, width, height or target style drift

### Requirement: Confirmed evidence and conversation
The system SHALL process idempotent client_request_id turns on ai using Aimon gpt-6.3-astra, retain revoked terms and limit clarification to one card of up to five questions.

#### Scenario: Corrections and ambiguous prices
- **WHEN** a user changes a price and applies a blanket rule
- **THEN** prior terms are revoked, incompatible units and materials are excluded, and quantity, columns, large totals, currency and fees needing confirmation are presented together

#### Scenario: Price or exchange lookup
- **WHEN** a public quote or six-hour cached FX reference is requested
- **THEN** the tool binds public DNS addresses, disallows redirects and nonstandard ports, caps responses at 1 MiB and 10 seconds, and requires explicit confirmation of dated sources or requests manual input on failure

### Requirement: WeChat review and delivery
The system SHALL provide template status, history, new sessions, Excel selection, multiline text, upload bubble and six assistant cards in Skyline.

#### Scenario: Adjust the reviewed result
- **WHEN** the owner edits price, quantity, rate or target mode
- **THEN** a current version recalculates synchronously without AI and a stale version fails with 409

#### Scenario: Deliver a revision
- **WHEN** a verified result is available
- **THEN** the owner can preview xlsx with menu, forward via shareFileMessage or menu fallback, and create another revision while ordinary attachments retain menu disabled
