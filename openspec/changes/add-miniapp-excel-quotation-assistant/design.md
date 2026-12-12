## Context

按 quotation_excel_assistant_spec.md、五阶段原型和本次输入限制实现，模型沿用 aimon 提供方的 gpt- 前缀，仅助手指定 gpt-6.3-astra。

## Goals / Non-Goals

独立开关默认开启并复用 QuotationAccess，用户只读写本人会话。通用 aiChatEnabled 不参与。保留现有页面、路由、权限和所有附件调用。仅增加 excelQuotationEnabled、可选预览参数和文件下载能力。

## Decisions

- 以 UUID 关联 sessions、messages、files，单模板绑定，换表新开会话。事务内按会话串行校验客户端请求号、忙状态和递增计划版本，异步推理在锁外运行。原文件与成品经 BusinessFileStorage 私有校验存储。生成新版本始终读原件。
- Python 通过参数数组与 JSON 通信。先拦截超限或异常压缩包，仅旧 xls 使用隔离临时目录及限时 soffice 转换。openpyxl 识别多表、合并表头、底色、候选数量、单位、汇总及已有公式。引擎按蓝图限定行列，Decimal HALF_UP 逐行取整到分后汇总并记录差值。数值写入后重新加载校验所有表名、合并、行高列宽以及写入格格式。失败不发布。
- 模型只提取规则及查价意图，不接收写入坐标权限。后端将改口、数量列、填写范围、异类材料、运费、大额和外币问题归并，联网证据与实际点选绑定。禁止未经确认入算。仅对明确匹配的单位给出建议。查价仅 HTTP(S) 标准端口，全部地址校验、连接绑定、无跳转、限时限量。失败提示手填。
- 工作台和我的由独立字段控制。上传气泡加六种助手卡，运行中两秒轮询。核对抽屉提交版本和局部值，同步回显服务端结果。成品可预览、转发、改价出新版，旧版本仍可下载。登出清除临时文件。

## Risks / Trade-offs

未知列、现有公式或不明确的数量不能凭位置覆盖。只对已识别列给出方案。旧格式以首次转换后的版式为校验基准。联网结果只作参考，测试用模拟网络与模型。模拟环境不能证明真机转发或线上模型可用。

## Migration Plan

新增三表，不回填旧业务数据。关闭开关可停止入口和服务。回滚前保留私有文件和数据，逆序撤表仅适用于可丢弃的本地测试库。

## 确认卡选填一体

- 旧的 manual 占位改成带 fields[] 的选项。每个字段包含 key、label、input_type（digit 或 text）、placeholder、unit、required 和可空 suggested_value。保留 quantity 列选择、columns 的 core/core_fx/cny、large.ok、remaining.web/blank 和 terms.included。columns.custom_fx 使用 fx_rate，large.custom_prices 和 terms.fill_quantities 按行 id 必填。remaining.custom_prices 不超过六行时至少填一行，明确其余留空，超过六行必填 bulk_note。web 仅展开缺参考价行，未填继续待确认。运费和开放追问使用 terms.custom_note 的 note。
- 小程序只显示所选选项的字段。单选项题自动展开，同一卡片保留 answers、answerInputs，切卡清空。数字键盘和多行文本保留键盘间距。参考价必须用户点选才填入，提交时剔除隐藏值。
- 消息保留 card_id、client_request_id、answers，新增可选 inputs，按题键和字段键两层组织字符串。会话锁内校验活动卡及选项白名单。数字匹配 /^\d{1,12}(?:\.\d{1,8})?$/D 且大于零，文本去首尾空白后至多 2000 字。非法请求返回 422。按选项、字段标签、值与单位拼接消息。answers JSON 存 choices 和 inputs，旧平铺答案视为 inputs 为空，无需迁移。幂等重试比对两者，变更返回 409。
- 数字先写台账，已补数量优先于模板空值。精算仅接受已识别数量列下的明确补值，保留列边界、已有公式及格式校验。纯结构化路径跳过模型。有 note 或 bulk_note 时清除已回答追问，带已确认台账合并提取一次并应用增量，未解决的口径继续追问。
- 同时缺数量和运费或说明时，选择已含运费或填写说明也能一并补数量。明确手填的数字优先于同次说明的模型提取结果。旧活动卡按原 id 临时重建，历史消息保持原样。若旧模板未保留可用数量列，保留历史可读并提示重新上传。
