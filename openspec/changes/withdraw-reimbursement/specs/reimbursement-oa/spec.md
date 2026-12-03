## ADDED Requirements
### Requirement: Initiator withdrawal
The system SHALL allow only the initiator to withdraw the latest pending reimbursement version and retain its files and decisions.
#### Scenario: Withdrawal after a partial approval
- **WHEN** the initiator confirms withdrawal before final approval
- **THEN** that version becomes withdrawn, pending approvals and future reminders stop, and a resubmission creates a new version at the first node
#### Scenario: Final approval wins a concurrent update
- **WHEN** the version has already completed
- **THEN** withdrawal is rejected and its outcome is preserved
