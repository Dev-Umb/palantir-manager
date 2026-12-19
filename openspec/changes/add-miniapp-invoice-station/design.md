## Context
票据以本人和客户端 UUID 标识。识别状态与报销状态独立。原件保存在私有业务盘，站内记录引用 StoredAttachment 与唯一 ReimbursementUpload。仅通过本人授权的预览接口读取。

## Decisions
1. 小程序首页、我的报销、批量上传选票区分别进入 station、station、station?mode=pick。以用户提供的 invoice-station-prototype.html 手机区域为视觉基准，按 invoice-station-technical-design.md 实现三态统计、选票横幅和编辑抽屉。保留原生导航与预览，模拟后台不进入产品。保留手工创建、上传并交给 AI、草稿和审批入口，所有既有字段继续由原表单提交。
2. /reimbursements/invoice-station 下 GET 列表，POST uploads/reserve 接收 files 元数据，POST uploads/confirm 接收 files UUID 列表并逐份返回结果，GET {item}/preview，PUT {item}，POST {item}/retry，DELETE {item}，POST drafts 接收 item_ids。工作台和 options 增加 invoice_station_enabled、station_available、station_available_cents、station_processing。
3. 校验扩展名、大小和 MIME，签名只允许临时键。确认时按文件互斥，复制后流式校验并在事务中创建附件。相同 SHA256 或不同文件同票号只提示。按组提交任务，重试只处理未完成记录，检查 revision 避免旧结果覆盖新任务。
4. 复用识别引擎和住宿定额规则。文本未命中的 2 MB 以内 PDF 每组最多 5 份尝试单页视觉识别，其余逐份续跑。日期缺失允许留空，按首个有效日期归组，摘要取首笔，无日期时按上传月。金额按分累计，任一笔缺金额时整份待核对，不计入合计。识别结果保留，人工明细优先，为同一原件多笔人工行写入真实唯一的 reviewed 候选并引用，避免伪造或重复来源。重识别须确认清空人工结果。
5. 按用户、站内记录顺序加锁，一次创建一个带 source 的批次和已读草稿。共享传统费用行构建器，失败原件留空待核对。释放仅针对当前草稿内未提交站内附件。提交和最终审批只更新本版所用附件，驳回与撤回展示实际版本状态，重提沿用同一报销单。历史 upload.reimbursement_id 永不重绑，传统 BatchFile 关联不变。
6. 列表只选本人未删除已确认数据，统计跨筛选，按报销状态、类别、日期、摘要或票号、识别状态过滤并分页。小程序只向校验过的 TOS 地址发无凭证 PUT，5 路并发且大文件至多 2 路。切号清除内存、请求和定时器。后台对账清理过期占位并标识无任务的超时识别。

7. 上线核对以现行服务为基线。保留原批量报销状态与文件接口各自限流、可配置的中断超时、内存及大文件临时目录清理。发票站独立使用 20 分钟阈值。业务盘拒绝删除时限频告警，保留私有对象与可追溯的对象键，确认及识别继续执行，过期占位仍软删除。其他临时故障保留占位供下次对账重试。

## Risks and verification
同票重复操作、旧任务回写、切号泄漏、草稿删除误解绑及历史版本损坏分别以事务锁、版本比对、会话隔离、精确关联和下载回归验证。使用假存储、模拟识别和小程序页面测试，保留生产数据。
