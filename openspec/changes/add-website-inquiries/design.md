## Context

必须改变的范围为官网发起咨询与明确提交、管理员接待和专用邮箱收取。必须保持现有微信登录、权限、审批、报价、官网品牌与电话、原邮箱、下载和本地草稿不变。允许隐藏普通员工的咨询入口与未连接时的邮件能力。必须可见的内容包括咨询来源、回复渠道、未读状态、发送失败与邮件同步结果。禁止推断访客身份、收件成功、在线状态和邮箱授权。

## Decisions

- Separate stateless JSON endpoints use a per-conversation random bearer secret. Persist only its digest. Never expose internal IDs, mail, client details or staff identity to guests. A visitor can see only their thread. Requests outside the public origin, malformed payloads, and excess traffic are rejected. No session cookie is required on the export site.
- Accept dedicated RFQs directly into Palantir. Keep mail-client drafts with a recognizable subject and explicitly distinguish them from website receipts. Read only the dedicated Feishu INBOX using a TLS connection. Display plain text and attachment names. Attachments stay in Feishu. Do not infer conversation ownership from a subject or sender.
- Use bounded, visible-tab polling in both clients. Avoid opening Palantir private broadcasting channels to unknown visitors. Return updated data after replies and retry safely after interruption. An emailed reply uses a distinct explicit action restricted to the original sender. No automatic responses to arbitrary visitor-supplied addresses.
- Use the same admin role check as approval controls, in server middleware before all admin reads and writes. Apply the check before looking up a conversation. Reuse navigation and the standalone Inertia entry pattern used by quotations to avoid replacing other deployed frontend bundles.
- Run mailbox access via isolated Python standard library protocols with timeouts and TLS verification. Pass secrets via standard input to a local process. Store the dedicated secret encrypted with the platform key. Do not expose it in props, logs, URLs or job arguments. Keep incoming messages isolated and deduplicate by mailbox epoch and UID.
- The approved production change is additive. Back up touched files and caches. Roll back by reverting the site release and affected application files while retaining new tables and messages. No global migration rollback. Local tests cover access, protocol simulation and retries. Live validation uses designated test records and self-addressed test mail only.

## Server-only mailbox provisioning

必须改变的范围为凭据维护。仅允许受信任的服务器控制台交互录入专用密码。必须保持现有邮箱绑定、加密字段、同步游标、定时同步、管理员访问、回复和官网公开联系方式。允许隐藏的内容限于原网页凭据录入控件及内部收发校验串。必须可见的内容包括邮箱地址、连接与收发验证状态、最近同步时间、手动同步结果和管理员来信。禁止推断邮件授权、代发新消息、读取私人邮箱或重置现有密码。

- Move the former administrator connect form to the hidden terminal prompt in xyc:sync-website-mail --connect. Reject noninteractive input and combined send flags. The credential is never a command argument. Transport validation and encrypted storage still use SalesMailbox.
- Retire the old POST route completely. The panel becomes a read-only connection summary with the existing manual sync action. No public code or credential handling changes are required on the export site.
- Suppress the internal correlation suffix of designated self-test mail in administrator JSON for historical and new messages. Leave original mail, customer-provided content, and stored data unchanged.
