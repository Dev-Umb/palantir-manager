## ADDED Requirements

### Requirement: Publish an offline presentation
The workbench SHALL accept a static ZIP from an authenticated steel girder manager and expose a unique anonymous HTTPS URL only after successful publication.

#### Scenario: Play a complete presentation
- **WHEN** a manager publishes an index.html and nested script, image and video assets
- **THEN** a guest opening the copied URL can run the animation and seek through the video using the original relative links

#### Scenario: Publish a single named HTML file
- **WHEN** the ZIP contains 吊车吊装演示.html and 打开说明.txt without an index.html
- **THEN** the share URL opens the uniquely named HTML entry with its relative asset paths preserved

#### Scenario: Reject invalid packages
- **WHEN** the archive lacks an entry point, exceeds extraction limits or contains unsafe paths
- **THEN** publication fails with a reason and no share link

#### Scenario: Keep management private
- **WHEN** a guest or a view-only user requests a publishing operation
- **THEN** access is denied and existing project and drawing permissions still apply

### Requirement: Large demo archives
The demo uploader SHALL accept ZIP files up to 512 MiB without changing other upload limits or relaxing full-archive validation.

#### Scenario: Update from a complete engineering export
- **WHEN** a manager uploads a 500 MiB project with no root or wrapper index and one web/dist/index.html at the project root, alongside other HTML and source material
- **THEN** only that web/dist tree is published, the existing share link opens its index, and the previous ready version remains available for rollback

#### Scenario: Ordinary offline package
- **WHEN** a root or single wrapper index exists or an ordinary archive contains a single named HTML file
- **THEN** the existing entry and relative asset links continue to work

#### Scenario: Reject an invalid update
- **WHEN** the ZIP exceeds 512 MiB, contains unsafe paths even outside the web tree, exceeds extraction limits or has ambiguous entries
- **THEN** the user sees an error and the current share link remains on the previous version

### Requirement: Withdraw a presentation
The workbench SHALL let a manager withdraw a deployment and report completion after origin removal and CDN invalidation.

#### Scenario: Withdraw one deployment
- **WHEN** withdrawal completes
- **THEN** new requests for the entry and its assets fail while other deployments remain available
