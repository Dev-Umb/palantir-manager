## ADDED Requirements

### Requirement: Private website communication
The platform SHALL receive explicit website RFQs and online visitor messages in isolated conversations. It MUST preserve local-only draft generation.

#### Scenario: Explicit quote submission
- **WHEN** a buyer confirms a valid project brief twice with the same request identity
- **THEN** exactly one quote appears in the administrator inbox and a receipt is returned

#### Scenario: Online conversation
- **WHEN** an administrator replies to the current visitor
- **THEN** the visitor with the active conversation secret sees the reply and can follow up without reading another thread

#### Scenario: Access boundary
- **WHEN** a visitor submits an invalid, unknown or expired credential or a request from a different origin
- **THEN** no private content is returned and no existing conversation is modified

### Requirement: Restricted sales inbox
Every administrative inquiry operation MUST require an authenticated admin role. The application SHALL keep adjacent navigation and notification access unchanged.

#### Scenario: Normal employee
- **WHEN** a signed-in non-administrator uses the application
- **THEN** the inquiry menu is absent and direct requests to the inbox, replies and mailbox routes fail

#### Scenario: Administrator
- **WHEN** an administrator reads, answers or closes a thread
- **THEN** the state is shared with other administrators and a new incoming message reopens the thread

### Requirement: Dedicated mailbox
The platform SHALL support secure, opt-in import from sales@en.xygmb.com without exposing email or credentials to visitors or staff without the admin role.

#### Scenario: Mail import
- **WHEN** the dedicated mailbox receives a message more than once with the same server identifier
- **THEN** only one message is visible, dangerous markup is inert and no attachment is downloaded by the browser automatically

#### Scenario: Mail unavailable
- **WHEN** the dedicated mailbox has not been configured or a connection fails
- **THEN** website inquiries and chat keep working without a false delivery acknowledgement

#### Scenario: Sending a reply
- **WHEN** an administrator explicitly sends an email reply
- **THEN** the only possible recipient is the original sender of that thread and delivery status reflects the mail transport result

### Requirement: Server-only credential management
The service SHALL only accept a dedicated mailbox credential via a non-echoing interactive server command and MUST never return it to either website. It MUST retain the existing encrypted connection and reject a failed change without overwriting it.

#### Scenario: No web credential configuration
- **WHEN** a browser user including an administrator opens the panel or attempts the previous mailbox connect URL
- **THEN** there is no credential form or write route and administrators retain connection status, manual synchronization and reply controls

#### Scenario: Fail closed when interactive input is unavailable
- **WHEN** a caller requests connection without interaction or combines it with a delivery test
- **THEN** the command fails without contacting the mail service or changing the saved credential

#### Scenario: Only operational mail status is shown
- **WHEN** an administrator lists or opens a dedicated diagnostic mail
- **THEN** it is identifiable as a test without exposing its correlation suffix, while ordinary email subjects are preserved
