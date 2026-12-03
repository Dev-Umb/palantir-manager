## ADDED Requirements
### Requirement: Reimbursement attachment size
The system SHALL accept supported reimbursement files up to and including 100 MiB in manual and batch mini-program uploads, subject to existing aggregate quotas and permissions.
#### Scenario: A file at the limit
- **WHEN** an authorized user attaches a supported file of 100 MiB within all aggregate quotas
- **THEN** the upload is permitted independently of recognition success
#### Scenario: A file exceeds the limit
- **WHEN** a file exceeds 100 MiB
- **THEN** the upload is rejected without removing previously accepted files
