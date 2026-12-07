## ADDED Requirements

### Requirement: Server-controlled mini-program AI conversations
The mini program SHALL expose conversational features only when the latest backend mini-program configuration explicitly enables them and existing authorization permits access.

#### Scenario: Configuration disabled or unavailable
- **WHEN** the configuration is disabled, missing or cannot be refreshed
- **THEN** the mini program hides the assistant, quotation chat and procurement analysis entries and a direct or fallback tool route cannot display, restore or submit a conversation

#### Scenario: Reopening after enablement
- **WHEN** the backend enables conversations and an authorized user reopens a relevant page or returns to the foreground
- **THEN** the existing authorized entries become available after refresh without a new mini-program release

#### Scenario: Closing an existing conversation
- **WHEN** a conversation page observes a disabled configuration
- **THEN** the page hides conversation content and controls, stops polling and ignores late responses without deleting stored business records

#### Scenario: Adjacent business functions
- **WHEN** conversations are disabled
- **THEN** eligible users can still browse procurement notices, copy source links and upload contracts, and other clients retain their existing behavior
