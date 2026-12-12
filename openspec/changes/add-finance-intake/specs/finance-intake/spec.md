## ADDED Requirements

### Requirement: Scoped finance intake
The application SHALL allow a finance user with the supplemental intake role to create customers and projects and upload project contracts without expanding existing edit or delete access.

#### Scenario: Authorized intake
- **WHEN** the designated finance user creates a customer and a project with a business owner
- **THEN** the records are saved and the user may upload a new contract or append a file to a contract of that project

#### Scenario: Boundaries
- **WHEN** the user attempts to edit a customer, delete a contract or replace historical attachments
- **THEN** access remains denied and financial editing remains available

#### Scenario: Ordinary finance
- **WHEN** another finance user lacks the supplemental role
- **THEN** the new actions remain unavailable
