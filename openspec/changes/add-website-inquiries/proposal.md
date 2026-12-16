## Why

The export site currently opens a local mail draft. A buyer who cannot send from their device has no direct route to a sales administrator. Administrators need a private way to respond in the browser and see actual mail arriving at the dedicated Feishu sales inbox.

## What Changes

- Add a visitor API for a single protected conversation, including explicit quote submission, text chat, product and project references, and idempotent retry.
- Add an administrator-only inbox, unread and closed states, chat replies and a dedicated incoming email view. Keep email content separate from any guest response.
- Allow only the dedicated sales mailbox to be connected over encrypted IMAP and SMTP. Keep the global application mailer and existing Feishu messaging untouched.
- Keep credential provisioning on the server. Retire the administrative credential form and HTTP write route while preserving mailbox visibility, verification, sync and replies.

## Capabilities

### New Capabilities
- `website-inquiries` receives and manages bridge enquiries and sales mail.

## Impact

Two independent sites share selected visitor endpoints. New tables, an isolated frontend entry, a narrow navigation change and an opt-in scheduled mailbox sync are required. No changes to existing roles, projects, business records, general notification recipients or public DNS beyond en.xygmb.com.
