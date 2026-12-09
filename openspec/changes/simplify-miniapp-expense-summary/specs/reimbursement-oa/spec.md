## ADDED Requirements
### Requirement: Compact mini program expense summary
The mini program SHALL group clearly categorized expenses for display only, sum integer cents exactly, and limit each displayed expense description to twenty Unicode characters. Unknown or ambiguous expenses SHALL share the single 其他费用 bucket. Original expense data and attachments SHALL remain unchanged.
#### Scenario: Multiple invoices in one category
- **WHEN** expenses clearly represent the same category such as postage or lodging
- **THEN** the detail page displays one category row with their exact summed amount.
#### Scenario: Ambiguous expense
- **WHEN** an expense cannot be classified reliably
- **THEN** its original amount is counted once under 其他费用 and its short line description is available on expansion.
#### Scenario: Invoice access
- **WHEN** a user needs supporting evidence
- **THEN** invoice preview, individual download and all-invoice ZIP remain accessible without showing verbose recognition metadata by default.
#### Scenario: Preserved approval
- **WHEN** an authorized current approver opens a reimbursement
- **THEN** existing approval controls and sequential authorization remain unchanged.

### Requirement: Canonical expense groups and attached originals
Batch drafts and reimbursement details SHALL sum each expense once, in integer cents, under the first nine evidenced categories or the single fallback, in this order: 加油费、高速过路费、住宿费、交通费、停车维保费、餐饮招待费、邮寄物流费、通信话费、办公打印费、其他费用. Lodging uses the already filled or manually corrected amount. Each original SHALL appear beneath its associated expense. Above three originals the attachment lists SHALL start folded and allow independent expansion. Folding SHALL preserve visible counts and outstanding review status.

#### Scenario: Shared originals and mixed invoices
- **WHEN** several expense lines share a PDF or an expense has multiple files
- **THEN** the corresponding originals are accessible from each expense with their original preview or download targets and each expense contributes its own amount once

#### Scenario: Manual review and history
- **WHEN** a user opens an existing draft with an unreadable attachment or changes a line description or amount
- **THEN** the editable line and review status remain reachable, the original stays linked, and the summary reflects current values without re-recognizing the file

#### Scenario: A short recognized line on a submitted version
- **WHEN** the authorized version detail is requested for an expense with a linked recognition candidate
- **THEN** the detail may include recognized_expense with that candidate's type and first description line; the display uses this hint only for an unchanged, otherwise unclassified description, and list responses do not load candidate results
