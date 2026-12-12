## Why

业务员需在微信中按客户 Excel 版式填报。口述价格会改口，数量、单位和币种会混淆，重建工作簿还可能破坏原表。

## What Changes

- 新增独立的报价单助手。仅上传 xlsx、xls，接收多轮文字或粘贴记录，使用 Aimon gpt-6.3-astra 提取参数。
- 按原型呈现上传气泡、解析、口径、参考、点选、逐行精算、成品预览和转发。所有金额由 Decimal 计算。
- 新增开关、三张表、八个私有会话接口、ai 队列任务、网络参考查询和 Python 引擎。使用现有业务文件存储。

## Capabilities

### New Capabilities

- `miniapp-excel-quotation-assistant` covers private quotation sessions, verified Excel edits and WeChat UI.

### Modified Capabilities

- None. Existing consumers keep their defaults.

## Impact

必须改变独立报价流程和两个小程序入口。必须保持通用 AI 开关、Word 报价、Web 报价、原查价、报销及普通附件行为。允许隐藏无权入口和未报价列。必须可见异常、作废、证据、核对、版本和校验。禁止推断未提供的价格、运保税费、单位换算和用户授权。不做图片或 OCR。

用户已明确要求校验后实施，仅限本地。无线上操作、发布或归档。客户模板不入库。
