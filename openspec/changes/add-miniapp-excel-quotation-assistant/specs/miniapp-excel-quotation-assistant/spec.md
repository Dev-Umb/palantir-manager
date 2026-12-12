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

### Requirement: Inline choices and values on a single clarification card
The assistant SHALL replace manual placeholders with selectable options carrying optional fields[] descriptors (key, label, input_type digit or text, placeholder, unit, required, suggested_value). Only the selected option authorizes its question's input keys.

#### Scenario: Submit confirmed numeric values
- **WHEN** a user selects a quantity column, columns.custom_fx with fx_rate, large.custom_prices, remaining.custom_prices or terms.fill_quantities
- **THEN** the assistant records choices and positive decimal strings by item id before calculation, preserves existing formulas, and makes no model call for a structured-only submission
- **AND** a blank quantity cell under an identified quantity header accepts an explicit quantity, while unrelated columns remain protected

#### Scenario: Confirm partial prices and optional suggestions
- **WHEN** up to six unpriced items remain
- **THEN** custom_prices accepts at least one row, labels unfilled rows as left blank and offers same-unit reference values for explicit use only
- **AND** web accepts listed prices and offers optional fields only for unmatched rows, leaving unanswered rows pending

#### Scenario: Extract only the written supplement
- **WHEN** more than six outstanding rows require remaining.bulk_note or an open question or freight needs terms.note through custom_note
- **THEN** the assistant clears the answered clarification, uses the updated ledger and extracts only submitted notes together once, retaining structured confirmations

#### Scenario: Protect input and tolerate retries
- **WHEN** a message includes card_id, answers, optional inputs keyed by question then field, and client_request_id
- **THEN** reject unknown keys, missing required fields, non-positive decimals, more than 12 integer or 8 fractional digits and trimmed text over 2000 characters with 422
- **AND** store choices and inputs in the existing answers JSON with a readable message, read legacy flat answers, and return 409 for a stale card or changed choices or inputs on a retry

#### Scenario: Edit while the session refreshes
- **WHEN** a single-option question opens or a choice with fields is selected
- **THEN** Skyline shows inline digit or multiline text controls with units, keyboard clearance and optional explicit suggestion buttons, including a lone custom_fx when no rate or domestic option is available
- **AND** polling preserves selections and edits for the same card id, a new card resets them, and confirmation validates and submits all selected values in one request
