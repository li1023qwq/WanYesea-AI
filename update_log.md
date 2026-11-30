# 晚夜深秋·AI插件 更新日志

## v1.6.0 (2026-11-30)  · 子比主题 9.2 适配

- 评论快捷回复屏蔽分别读取普通评论与论坛评论配置，避免两者同时启用时遗漏论坛语句。
- AI 草稿副标题优先调用主题元数据写入函数，使 `zib_other_data` 与主题缓存同步。
- AI SEO AJAX 的备用响应保持子比前端使用的扁平 JSON 结构；保留现有 `init` 回调接管时机及编辑权限校验。

## v1.5.6 (2026-11-02) · 适配官方 AI 1.5.0 汉化

### 变更

- 官方 WordPress AI 插件界面汉化适配至 **1.5.0**：增量词条 **401** 条，运行时表扩充至 **1482** 条；覆盖文本转语音、MCP 访问、WebMCP、内容验证（C2PA）、修订变更摘要、区块容器标签、能力浏览器 DataViews 与日志按龄删除等新界面。
- DOM 动态汉化根节点补充 `#ai-mcp-access-root`、`#ai-abilities-explorer-root`，以及 `.ai-text-to-speech-panel`、`.ai-mcp-access`、`.ai-revision-change-summary`、仪表盘状态 / 能力卡片等选择器。
- 合并脚本纳入 `ai-zh-cn-strings-1.5.php`；抽取官方文案 **1310** 条，运行时覆盖率 **100%**。

### 说明

- 核心生成链路（`wp_ai_client_prompt`、自定义 / 中转 Provider、出站网关、草稿与评论回复）本身不依赖 1.5 的 Abilities schema 破坏性变更，本次以汉化与 DOM 适配为主。

## v1.5.5 (2026-10-25) · 网关回归入站接入点

### 变更

- **「网关」Tab 改回入站定位**：现在这里展示的是本站已经跑起来的对外接入点，而不是出站中转站表单。一个 Base URL、一份密钥、一组可直接复制的示例代码（OpenAI 兼容 / Responses / Anthropic Messages / Token 计数 / cURL / Python / Node），其他端（Codex、Cherry Studio、Cline 等）填这三样即可直接调用，无需理解本站的供应商与路由结构。
- 顶部状态条显示网关运行状态、Base URL 与复制按钮；可用模型列表折叠为可展开摘要，避免 80 多个模型 ID 撑爆面板。
- 「访问密钥」支持在后台直接创建，明文只在创建当次显示并自动尝试写入剪贴板，可吊销、可删除；「最近调用」表格展示协议、Provider / 模型、状态码、Token 与耗时。
- 端点总开关与状态条联动：切换后立刻刷新接入块，不再需要整页重载才看到变化。

### 修复

- **密钥「吊销 / 删除」按钮点了没反应**：`30-ai-gateway-admin.php` 的两个处理器读 `$_POST['key_id']`，而 `assets/wanyesea-ai-gateway.js` 提交的是 `id`，导致始终返回「缺少密钥 ID」。现在两种字段名都接受。
- **端点开关保存后面板状态不更新**：`wanyesea_ai_ajax_gateway_panel_refresh` 原先只返回密钥表与日志表，状态点仍显示旧值。现在同时返回 `access_html` 与 `endpoint`，前端切换后同步刷新。
- **密钥名称输入框与明文框在后台消失**：模板用 `wp_kses_post()` 包裹插件自产的 HTML，`<input>` 被 KSES 过滤掉。改为直接输出（相关输出均已 `esc_html` / `esc_attr` 转义）。

### 测试

- `scripts/smoke-test.php` 全量通过；补充验证端点开关（503 → 401）、密钥创建 / 吊销 / 删除、面板刷新与入站 URI 识别。

## v1.5.4 (2026-10-25) · 网关改为出站方向

### 变更

- **网关定位为出站**：原「入站端点 / 访问密钥」面板已从后台移除，「网关」Tab 更名为 **出站网关**，改为接入 One API / New API / 本地 OpenAI 兼容服务，把本站 AI 请求转发出去。对外暴露的入站接口（`wanyesea-gateway/v1`）后端逻辑保留不变，仅不再提供后台管理界面。
- 出站网关改用独立工作台 `assets/wanyesea-ai-gateway.js` 渲染，支持多卡片、自动保存、测速、获取模型与能力勾选。
- **出站网关支持预置**：工具栏新增网关类型下拉（晚夜深秋中转 / One API / New API / 本地 OpenAI 兼容服务），选中后点「添加网关」，名称、协议、根地址自动填好，只需补 API Key；预置目录可通过 `wanyesea_ai_gateway_presets` 过滤钩子扩充。

### 修复

- **出站网关「启用后保存无效」**：slot 的启用开关此前只写入网关配置，没有同步 `wanyesea_ai_provider_flags`，注册表仍按未启用把它挡在路由之外。现在保存 slot 会一并同步 Provider 开关，供应商页反向切换时也会写回 slot，两侧状态保持一致。

### 测试

- `scripts/smoke-test.php` 新增出站网关 slot 与 Provider 开关的双向同步用例：显式关闭 flag 后启用 slot 应变为已启用，停用 slot 后应回到未启用，并校验注册表 `enabled` 结果。

## v1.5.3 (2026-10-25) · 路由与流式边界加固

### 修复

- **“获取模型”可能直接触发致命错误**：模型探测流程调用的 `is_definitely_non_text_model()` 及配套能力推断方法原先未实现，点击“获取模型”会因未定义方法中断。现已补齐 `infer_capabilities()`、`capabilities_for_probe_bucket()` 与 `is_definitely_non_text_model()`；未知模型保持 `unknown`，不会被误判为非文本，也不会被自动路由为文本。
- **显式路由可能被静默改投其它上游**：请求指定 Provider / 模型时，原先 Provider 不存在、未启用、能力不匹配或模型不在模型池中仍可能继续走兜底路由。现在显式组合严格校验并直接返回错误；仅当模型池确实为空时，才允许管理员填写模型 ID。
- **流式错误可能被记成成功**：SSE 上游返回 `error` 事件时，现在立即停止读取、记录 `502`，不发送结束块，也不更新密钥成功状态。
- **流式末行可能丢失**：cURL 结束后补发无换行尾部缓冲；`curl_exec()` 失败时即使 HTTP 状态为 200 也按失败处理。
- **结束事件可能重复**：OpenAI 与 Anthropic 流式结束块统一经 `encode_finish_once()`，每个响应最多发送一次。
- **REST 鉴权绕过范围过大**：网关 URI 改为精确匹配 `/wp-json/...` 与 `?rest_route=`，不再因路径中任意包含 `wanyesea-gateway` 就放行。
- **Provider 配置未随备份恢复**：备份快照与恢复现已纳入账号、模型库、Provider 开关和显示名四项配置，并在恢复后刷新相关缓存。
- **旧账号 ID 未持久化**：历史账号缺少 ID 时，生成后写回选项，后续请求保持稳定。
- **显式 `unknown` 能力被误当作文本模型**：模型能力明确为 `unknown` 时不再自动推断为 `text`。
- **NVIDIA 模型几乎全部显示“未知”**：NIM 的 `/models` 仅返回 ID，不含能力字段。现按 NVIDIA 模型家族推断文本、视觉、嵌入、重排、图像与语音能力；旧缓存中的 `legacy/unknown` 会在读取时自动重新推断，无需重新获取或手工逐项设置。

### 变更

- 自建网关隐藏“恢复官方”，端点提示明确要求填写根地址；Google 原生 Provider 隐藏复制；模型勾选失败后重新加载详情。
- 备份 / 导出前提示 API Key 明文风险，导入时提示覆盖范围。
- 官方 WordPress AI 插件界面汉化适配至 **1.4.0**：词条表扩充至 **1081 条**，覆盖新增的内容翻译、标题 / 别名 / Meta 描述生成、内容分类、摘要、输入联想、媒体库图像编辑与设置页；补齐 `gettext_with_context`、`ngettext`、`ngettext_with_context` 和 script module 翻译时序，编辑器 iframe 内文案也会同步汉化。

### 测试

- `scripts/smoke-test.php` 新增模型能力推断、NVIDIA 仅 ID 响应与旧缓存重算、探测分桶与“明确非文本”正反例，以及入站 URI 正反例、显式 Provider / 模型校验、空模型池与池外模型、`unknown` 能力、备份恢复、旧账号 ID 持久化及 finish 去重用例；PHP 8.2 / 7.3 均通过。
- 汉化词表提取 995 条 1.4.0 官方文案，运行时表 1081 条全部覆盖；合并脚本校验 `%s`、`%d`、`%1$s` 等占位符一致性。

## v1.5.2 (2026-10-24) · 模型清单自适应

### 修复

- **厂商下线默认模型后，真实模型全被挡在门外（严重）**。`preferred_model_hint` 原本是「已知模型」的唯一来源，而那张表同时被当作开发者模式的**白名单**。SenseNova 把 `sensenova-6.7-flash-lite` 下线、换成 `6.8` 之后：
  - 管理员在「设置 → AI」开发者模式里选任何真实模型（`kimi-k3`、`glm-5.2`…），保存时都被 `sanitize` 悄悄改写成那个**已不存在**的 ID —— 界面看着保存成功，实际存进去的是死模型；
  - 生成时按死 ID 请求，厂商返回 `404 model is not found`；
  - 现象极具误导性：Key 正常、端点正常、模型列表里明明有可用模型，错却出在本地白名单。

### 变更

- **新增 `wanyesea_ai_custom_provider_known_text_model_ids()`**：模型清单改为按可信度派生 —— ① 管理员在「厂商设置 → 模型」里勾选启用的模型 → ② 配置里的默认值兜底。只读本地选项，不发 HTTP（这条路径会被「读取开发者选项」调到）。
- **白名单改为「清单非空才判断」**：清单为空（完全不知道有哪些模型）时**放行**，宁可在生成时由厂商报错，也不要在本地把合法模型误判成非法。清单非空时必须命中。
- **开发者选项清洗不再因白名单过期而改写合法模型**：只对「空值」和「出图模型」回退，不再把「不认识」当成「不能用」。
- 文本 / 视觉默认模型改为「配置默认值仍存在于清单中就用它，否则用清单第一个」，不再硬编码某一家厂商某个具体模型名。
- SenseNova 默认值更新：文本 `sensenova-6.7-flash-lite` → `sensenova-6.8-flash-lite`；图像 `sensenova-u1-fast` → `sensenova-u1.5-lite`。连接器描述里注明「实际可用模型以『厂商设置 → 模型』获取到的列表为准」。

### 说明

- 这次改的是**根因**（把「一个写死的字符串」当成「全部可用模型」），不是只把三个字符串改新。厂商以后再下线模型，只需在「厂商设置 → 模型」重新获取一次即可，不用改代码。
- `scripts/smoke-test.php` 新增 9 项断言覆盖此场景，并已做负向验证（回退修复后 4 项立即变红）。

## v1.5.1 (2026-10-24) · 微网关与路由重构

### 新增

- **入站网关**：对外暴露 OpenAI 兼容 `POST /wp-json/wanyesea-gateway/v1/chat/completions` 与 Anthropic Messages 兼容 `POST /wp-json/wanyesea-gateway/v1/messages`，另提供 `GET /models`。任意客户端凭自建密钥即可调用。
- **访问密钥**：`wyk-` 前缀，支持名称、能力白名单、RPM 限流、Token 配额、启用 / 吊销 / 删除；明文只在创建时返回一次，库中仅存 `sha256`。
- **统一 Provider 注册表**：把官方 Connectors、自定义 Connectors、统一网关 slot 收敛为一份只读描述（`type= native | custom | gateway`），入站网关与路由都从注册表取上游。
- **统一路由**：新增「路由」Tab，支持文本 / 图像全局默认 + 按 ability / feature / source 的特例覆盖；优先级为“显式模型 → ability → feature → source → 全局默认 → 首个可用”。
- **三种上游协议**：OpenAI 兼容、Anthropic Messages、Google Gemini（官方域名走 `v1beta` 原生协议，走中转时按 OpenAI 兼容处理）。
- **SSE 流式**：逐段透传并统一转换为入站协议；设置 `X-Accel-Buffering: no` 并清空输出缓冲，宿主机不支持时自动降级为非流式。
- **可观测**：新增调用日志表（时间 / 密钥 / 协议 / Provider / 模型 / 状态 / Token / 延迟 / IP），滑动窗口 RPM 限流，日志按保留天数自动清理。
- **后台结构**：Tab 调整为「开始 / 供应商 / 网关 / 路由 / 功能 / 诊断 / 界面汉化 / 更新日志 / 备份导入」；旧 `connect / test / draft / comment` 书签自动映射。
- **备份扩展**：备份与导出纳入端点配置、路由、出站中转与密钥元数据（仅前缀与限额，不含 hash / 明文）。

### 变更

- 「统一网关」拆分为「供应商 → 出站中转」与「网关（入站）」；草稿与评论回复合并到「功能」，AI 测试更名为「诊断」。
- `14-*` / `18-*` 同号文件重编号为 `34-*` / `35-*` / `36-*` / `37-*`，消除加载顺序歧义。
- 删除依赖已移除 CSF 框架的死代码：`includes/options.php` 与 `includes/options/*.php`，以及无调用者的测试页渲染函数。
- `filter_csf_save` / `on_csf_saved` 更名为 `filter_saved_options` / `on_options_saved`，旧名保留为 `_deprecated` 包装。

### 说明

- 入站网关默认关闭；启用后请先创建访问密钥。`allow_anonymous` 只建议在本机调试时开启。
- 一期入站仅开放文本对话；图像能力仍只供插件内部功能使用。

## v1.5.0 (2026-09-15) · 自动备份

### 新增

- **定时自动备份**：基于 WP-Cron 的周期任务（`wanyesea_ai_backup_cron`），周期可选关闭 / 每 12 小时 / 每日 / 每周。
  设置保存后立即重建任务；开关开启但任务缺失时（`init` 20）自动补建；**停用插件时清除定时任务**，不留无主 cron 事件。
- **保存设置时自动备份**：每次点「保存设置」前留档。带内容指纹去重 —— 配置与最近一份完全相同时自动跳过，不会刷出一堆无差异备份。
- **分类保留策略**：手动备份与自动备份**分开计数**（默认 10 / 5，各可调 1–50），自动备份不会挤掉手动备份。
  原「统一保留 20 份」改为按分类裁剪。
- **立即执行一次**：备份 Tab 新增按钮，手动触发一次定时自动备份。
- 备份列表增加「手动 / 自动」徽标；卡片显示**下次执行时间**。
- 新增 AJAX：`wanyesea_ai_backup_run_now`。

### 修复

- **恢复备份可能清空配置**：原逻辑先写入「恢复前自动备份」再 `array_slice(-20)` 裁剪，若被恢复的正好是最旧那条，
  会在读取 `$backups[$key]['options']` **之前**就被裁掉，导致取到 `null` 并写空整个配置。
  现已改为**先取出待恢复内容，再备份与裁剪**。
- 备份 option 改为 **不参与 autoload**（`update_option(..., false)`）。备份含 API Key 且体积随历史增长，
  此前每次请求都会被载入内存。
- 同一秒内连续备份会互相覆盖，现为冲突时追加随机后缀，保证 key 唯一。

### 默认值说明

定时自动备份默认**关闭**（避免在未确认的情况下静默产生计划任务）；「保存设置时自动备份」默认**开启**（有去重保护）。

## v1.4.0 (2026-09-15) · 主文件改名与规范统一

### ⚠️ 变更：主文件 index.php → wanyesea-ai.php

主文件改为符合 WordPress 约定的 `wanyesea-ai.php`。`index.php` 保留为**转发桩**（不含插件头，不会被识别成第二个插件），
用于兼容激活项里仍是 `WanYesea-AI/index.php` 的存量站点：

- WordPress 加载 `active_plugins` 时**不校验插件头**，只检查文件存在且以 `.php` 结尾，因此转发桩可保证功能不中断；
- 进入任一后台页面时，`wanyesea_ai_maybe_migrate_active_plugin_basename()`（`admin_init`）自动把激活项改写成新 basename，
  插件列表随即显示为已启用；
- 经 GitHub 更新时，WP 的 `Plugin_Upgrader` 以 `clear_destination => true` 递归删除旧插件目录后再解压新包，
  **不会出现新旧两个主文件并存**；新包同时包含转发桩，未迁移的站点更新后依然可用。

### 变更：选项名 WanYesea_AI → wanyesea_ai_options

- `wanyesea_ai_maybe_migrate_option_name()`（`plugins_loaded` 1）一次性搬迁，仅在旧值存在且新值未建立时执行；
- 备份列表 `*_backup` 同步搬迁；旧值保留一份以便回滚，读取一律走新名。

### 变更：菜单 slug WanYesea_AI → wanyesea-ai

与 text domain、资源 handle 统一为小写短横线风格（对齐 `wanyesea-vip`）。UI 注册表与 `add_menu_page` 共用同一常量，侧栏不受影响。

### 规范统一

- 类名前缀 `Wanyesea_AI_*` → `WanYesea_AI_*`（31 个类，含 `class_exists('...')` 字符串引用一并处理）
- 新增常量 `WANYESEA_AI_FILE` / `WANYESEA_AI_URL` / `WANYESEA_AI_PATH` / `WANYESEA_AI_VERSION`；
  旧 `WanYesea_AI_url` / `WanYesea_AI_path` 保留为别名仅供外部兼容，内部调用全部改用新常量
- 新增 `wanyesea_ai_plugin_basename()` / `wanyesea_ai_option_name()` 单一入口，消除 basename 与选项名的硬编码散落
- 同步更新 `.github/workflows/release.yml` 与 `scripts/build-release.ps1` 的主文件引用

### 新增

- `scripts/smoke-test.php`：加载冒烟测试。桩掉 WP 函数后 include 主文件，校验常量/函数/类/钩子是否正常装配。
  本次就是靠它发现「`includes/functions.php` 模块目录路径写错、26 个模块全部未加载」的致命问题。
  运行：`php scripts/smoke-test.php`（不随发布包分发，已在 `.distignore`）

## v1.3.2 (2026-09-15) · 兼容性审查修复

审查基线：WordPress 7.1 / 官方 `ai` 1.3.0 / 子比主题 9.1。核对结论：插件使用的 `wpai_*` 钩子与 `WordPress\AI\*` 接口**全部仍然有效**，未踩废弃接口；本版修复的是审查中发现的静默失效与规范欠债。

### 修复

- **视觉模型识别失效**：`10-custom-openai-text.php` 在 `foreach` 外引用尚未定义的 `$model_data`，且调用了不存在的 `wanyesea_ai_openai_compatible_model_supports_image_input()`，双重原因导致所有中转文本模型都被当作纯文本模型。现补齐该函数（按 `input_modalities` 判定），并把能力集合计算移入循环逐个生成
- **评论回复「模型列表」恒返回 500**：`22-ai-comment-reply.php` 误调 `wanyesea_ai_post_draft_list_post_draft_models()`，实际函数为 `wanyesea_ai_rest_list_post_draft_models()`
- **核心「设置 → 连接」无法断开密钥**：`pre_option_` 优先级高于数据库读取，管理员清空密钥后仍拿到插件旧值。新增 `add_option_` / `update_option_` / `delete_option_` 双向同步，核心侧改动即回写插件选项

### 改进

- **文本域归位**：13 处借用 `zib_language`（子比主题域）的字符串改为插件自有的 `wanyesea-ai`
- **补上翻译加载点**：新增 `Domain Path: /languages` 与 `load_plugin_textdomain()`，此前只声明 Text Domain 却无加载点
- **后台 UI 提示不再刷屏**：「建议启用 WanYesea UI」仅在本插件页与插件列表页显示
- **文件加载顺序固化**：`includes/functions.php` 补显式 `sort()`，不再依赖 `scandir` 的文件系统顺序
- **命名规范化（向后兼容）**：新增 `WANYESEA_AI_URL` / `WANYESEA_AI_PATH` / `WANYESEA_AI_VERSION`，以及 `wanyesea_ai_option_name()` / `wanyesea_ai_get_option()` / `wanyesea_ai_reset_cache()`；旧的 `WanYesea_AI()` 转为 `@deprecated` 包装，384 处既有调用零破坏
- **Connector 自动批准可关闭**：新增 `wanyesea_ai_auto_approve_connectors` 过滤器（默认 `true` 保持兼容）

### 校验

- PHP 7.3.4 / 8.2.9 双向 lint：26 个 PHP 文件零语法错误
- 内部函数调用全量可解析，仅剩 `wanyesea_ui_*` 外部函数且均有 `function_exists` 保护
- 与 zibll / ai / WanYesea-UI / WanYesea-API 交叉比对 384 个全局函数，重名数为 0


## v1.3.1 (2026-09-15)

### 改进

- 后台样式重做：统一「晚夜深海」青绿品牌色，对齐 WanYesea UI 变量；去掉 CSF 遗留装饰与冲突的页头渐变
- 厂商卡 / 环境检测 / 统一网关 / AI 测试 / 备份区配色与深色模式一并整理

## v1.3.0 (2026-09-15)

### 重构

- **后台全面适配 WanYesea UI**：弃用子比 CSF 设置框架，改为卡片式 `wy-adm` 布局（与 API / 壁纸插件一致）
- **AI 测试页合并**：原「设置 → 晚夜深秋-AI测试」并入本插件「AI 测试」Tab；旧链接自动跳转
- 备份 / 导入导出改为本页 AJAX（不再依赖 CSF export / 子比 ajaxform）
- 统一网关启用开关改为 `wy-adm__switch`；保存钩子改为 `wanyesea_ai_options_saved`

### 依赖说明

- 建议启用 **WanYesea UI**；选项键仍为 `WanYesea_AI`，配置可平滑沿用

## v1.2.5 (2026-06-03)

### 新增

- **子比主题 AI SEO 适配**（`23-zib-ai-seo-compat.php`）：一次 AI 请求批量生成自定义 SEO 标题、关键词、描述（JSON），避免原主题连续三次请求导致仅标题成功
- 遍历已配置文本模型：OpenAI 中转、自定义 Connector、统一网关、`wpai_preferred_text_models` 及 WordPress「设置 → 连接」已连接厂商；直连 `chat/completions` 与 `wp_ai_client_prompt`（含 JSON Schema）双路径回退
- 批量失败时按字段回退子比原生 `zib_ai_seo_run_field`；与 **WanYesea-API** REST `ai-seo/generate` 共用 `wanyesea_ai_generate_zib_seo_all()`

### 修复

- **RequestAuthenticationInterface instance not set**：中转元数据目录与 OpenAI 兼容文本模型支持 Registry 鉴权回退；`wanyesea_ai_ensure_ai_client_auth` 每请求仅注册一次中转 Provider，后续仅重新注入鉴权（不再反复清空静态缓存）
- **`wp_ai_client_before_generate_result`**：发请求前对当前模型执行 `bindModelDependencies` 并绑定 HTTP 传输器
- 子比 `ai_seo_generate` AJAX 由本插件接管（移除 `nopriv` 未登录入口）；补充权限校验

### 改进

- SEO 批量生成期间复用文本 Ability 出站 HTTP 超时延长（`wanyesea_ai_text_ability_running`）
- 过滤器：`wanyesea_ai_zib_seo_model_pairs`、`wanyesea_ai_zib_seo_max_tokens`、`wanyesea_ai_zib_seo_request_timeout`、`wanyesea_ai_zib_seo_max_execution_time`

### 依赖说明

- 需 **WordPress 7.0+** 与官方 **AI** 插件（`wp-content/plugins/ai`）
- 子比 **8.9+** 且开启「独立 SEO 字段」与「AI SEO」（`ai_seo_s`）

## v1.2.4 (2026-05-23)

### 新增

- **AI 文章草稿**：后台「文章 → 所有文章」一键批量生成符合子比主题格式的草稿；支持选择模型、关键词与篇数，后台异步生成；AI 生成文章可显示底部声明（样式对齐子比版权声明）
- **AI 评论回复**：评论过审后自动根据文章内容与上下文生成个性化回复；默认以文章作者身份回复，前台可显示 AI 标识
- **评论回复屏蔽**：自动跳过子比「系统快捷回复」与评论者「我的快捷回复」；支持在设置中自定义屏蔽语句（每行一条）

### 改进

- 评论自动回复采用 WP-Cron + `shutdown` 双保险调度，改善本地/Windows 环境 Cron 不触发导致无回复的问题
- 自动回复失败时在后台评论列表显示「AI 回复失败」及悬停错误详情

## v1.2.3 (2026-05-23)

### 改进

- **界面汉化重做**：运行时翻译（gettext / gettext_with_context + wp.i18n.setLocaleData + DOM MutationObserver），词条表扩至 707 条
- **GitHub 更新**：移除后台自定义仓库字段，固定 `li1023qwq/WanYesea-AI`；推送 `v*` 标签由 Actions 自动打包 Release
- **修复**：内容分类（分类项建议）与编辑建议等文本 Ability 执行前预热 AI Registry，避免误报「请确认已连接支持文本生成的提供商」
- **修复**：内容分类「约 150 词」门槛对中文正文误判（`wp.wordcount` 按空格分词）；中文站点按约 300 字等效启用建议按钮，并更新提示文案
- **修复**：分类项/编辑建议等仍报「请确认已连接支持文本生成的提供商」——强化文本 Registry 预热（中转模型 bind、探测模型 ID、开发者指定模型；REST 双钩子）
- **修复**：内容分类 REST `504 Gateway Time-out`——编辑页改为轻量预热（取消每次强制 /models 刷新、每请求只预热一次），并延长文本 Ability 的 PHP/HTTP 超时
- **修复**：仅配置 NVIDIA / SenseNova 等自定义 Connector 时内容分类报 `unsupported_model`——编辑页轻量预热绑定 hint 静态文本模型（不依赖 GET /models）
- **修复**：SenseNova 等内容分类/JSON 结构化输出报 `unsupported_model`——OpenAI 兼容模型元数据补充 `outputMimeType` / `outputSchema` 声明；优先列表过滤未连接官方厂商
- **修复**：内容分类 REST `504` / `rest_ability_invalid_method`——文本 Ability 执行期间跳过 GET `/models` 与 Registry 元数据全量探测；编辑页 `apiFetch` 中间件对 `ai/*/run` 强制 POST
- **修复**：内容分类 `prompt_client_error` / `model is not found`（HTTP 404）——校验「设置 → AI」文本实验开发者选项，自动剔除出图模型（如 `sensenova-u1-fast`）与未配置厂商，并回退到 `sensenova-6.7-flash-lite` 等 hint 文本模型
- **修复**：内容分类 `json_schema.name is required`（HTTP 400）——OpenAI 兼容文本模型发送结构化输出时补全 `response_format.json_schema.name` / `schema` 信封（SenseNova 要求）
- **修复**：内容分类 `guided_grammar` / `Unsupported tokenizer`（HTTP 400）——SenseNova（Qwen 系）不再发送 `response_format`（避免 grammar 编译）；在 `parseResponseToGenerativeAiResult` 中规范化松散 JSON（`[{term,confidence}]` → `{"suggestions":[...]}`、剥离 markdown 代码块）
- **改进**：编辑建议界面与内容中文化——补全「已添加 N 条建议」等词条；中文站点为 `ai/editorial-notes` 等追加「与正文同语言」系统指令；Notes 保存/REST 返回时将 `[READABILITY]` 等标签汉化为 `[可读性]`（含历史数据与去重兼容）；DOM 脚本作兜底

## v1.2.2 (2026-05-23)

### 新增

- **GitHub 自动更新**：后台「更新日志」可填写 `owner/repo`；或通过 `WANYESEA_AI_GITHUB_REPO` / 过滤器配置
- WordPress「插件」页显示新版本、支持 Release 附件 `.zip` 一键升级；插件列表提供「检查更新 / GitHub」快捷链接
- 私有仓库可选 `WANYESEA_AI_GITHUB_TOKEN`；API 失败短时缓存，避免频繁请求

## v1.2.1 (2026-05-23)

### 改进

- **AI 统一网关**接入「晚夜深秋-AI测试」：已启用网关出现在文本/图像测试卡片，加载模型优先使用本地模型池
- **AI 连接 → 环境检测**新增「统一网关」区块，支持与厂商端点相同的 HTTP 探测
- 网关 Provider 纳入 `wanyesea_ai_get_provider_effective_endpoint`、Anthropic 探测头、Connectors 元数据与环境变量密钥解析链

## v1.2.0 (2026-05-23)

### 新增

- **AI 统一网关**：后台新菜单「AI 统一网关」，支持多个 One API / New API 站点注册为独立 Provider（`wanyesea-gateway`、`wanyesea-gateway-*`）
- **双协议**：OpenAI Compatible 与 Anthropic Messages；本地模型池 + 一键拉取 `/models` + 能力勾选（文本 / 视觉 / 生图）
- **出图增强**：网关生图先 `chat/completions`（`modalities: image`），失败再 `images/generations`；自动解析 Markdown / URL / base64 并转 inline
- **密钥**：环境变量 / `wp-config` 常量（`WANYESEA_AI_*_API_KEY`）优先于选项；网关密钥可在此页填写并同步 Connectors
- **可选 GitHub 更新检查**：通过过滤器 `wanyesea_ai_github_updater_config` 配置 Release API

### 改进

- 厂商中转 Base URL 规范化（`Wanyesea_AI_Relay::normalize_relay_base_url`）
- 网关 Connectors 自动审批、中转站 `favicon` 图标、出站主机白名单
- **AI 统一网关**：修改后自动保存；切换 CSF 标签页会重新加载；未改动的 API Key 不再因保存被清空

## v1.1.2 (2026-05-22)

### 修复

- **特色图 Alt / 导入 REST 500「此站点遇到了致命错误」**：`wanyesea_ai_rest_request_reset_json_params()` 误将 `WP_REST_Request::$params` 置为 `null`，`get_json_params()` 再次解析时触发 PHP 致命错误；改为重置 `parsed_json` 并正确写入 `params['JSON']`
- **特色图 Alt / 导入缓存与请求体**：缓存未命中时 REST 返回 `wanyesea_editor_flow_cache_miss`（400）；`wp-api-fetch` 内联中间件提前注册；出图 CDN URL 拉取后写入 transient
- **块编辑器 `shop_cat` / `plate_cat` REST 403**：子比主题分类法未绑定普通 `post` 时，对带 `post=` 的 GET 返回空列表，消除控制台噪音
- **写文章「Generate featured image」生成提示词失败**：`wanyesea_ai_model_metadata_supports_image_input()` 误用 `SupportedOption::getId()`（AI Client 仅有 `getName()`），导致 `ai/image-prompt-generation` 回调抛异常
- **特色图后续 Alt 文本 / 导入媒体 `invalid_json`（此响应不是合法的 JSON 响应）**：编辑器链路统一 stub 已配置厂商的 GET `/models`；SenseNova 等在加速模式下直接走静态 fallback；拉长视觉 `chat/completions` 超时；`ai/image-import` 改用轻量 base64 校验并提高 REST 内存上限；出图结果写入用户级 transient，`wanyesea-ai-editor-image-flow.js` + REST 预处理改为小 JSON（Alt 用 `attachment_id`，导入用缓存 base64），避免重复 POST 数 MB 导致网关/PHP 返回 HTML
- **OpenAI + New API / One API 中转**：「检测端点」有模型但「加载模型」为空、文本测试报 `No models found for provider "openai" that support text_generation`——官方 `OpenAiModelMetadataDirectory` 仅识别 `gpt-*` / `o1` 等 ID，中转 `/models` 常返回 `openai/gpt-4o`、`claude-*`、`deepseek-chat` 等；新增元数据装饰器合并 HTTP 探测的对话模型并写入 `text_generation` 能力
- **中转文本测试 Forbidden (403) / admin-ajax 500**：官方 `ai-provider-for-openai` 文本走 `/v1/responses`，多数中转仅支持 `/v1/chat/completions`；启用中转时注册 `Wanyesea_AI_Relay_OpenAi_Provider` 自动改用 chat/completions
- **已选模型仍报 No models found for text_generation**：根因是「加载模型」走 HTTP `/models`，测试却走 AI Client Registry 二次能力筛选，二者列表不一致；测试页改为与加载列表同源，中转 OpenAI **直接用所选模型 ID 调 chat/completions**；保留模型 ID 原样（如 `64/gpt-5.2`）
- **加载模型与检测端点不一致**：中转开启时「加载模型」改为与「检测端点」相同的 HTTP `/models` 列表（文本 = text + other，图像 = image），不再依赖「AI Client 已校验」；修复空列表被静态缓存导致始终 0 个模型
- **测试页文本已成功仍显示「未校验」**：徽章与连接页判定对齐中转场景；`wanyesea_ai_ensure_ai_client_auth` 每次调用都会重新注册中转 OpenAI Provider
- **「设置 → 连接」仍显示「设置」而非「已连接」**：覆盖核心 `script_module_data_options-connectors-wp-admin` 的 `isConnected`；REST 保存密钥前预热 Registry
- **连接页 Fatal**：`wanyesea_ai_connectors_rest_prepare_validation` 误 `unset($response)`；改为始终原样返回 `WP_REST_Response`

### 改进

- 中转文本模型优先列表默认不再截断为 24 个（`wanyesea_ai_relay_official_text_model_preference_limit` 默认 `0` 表示不限制）
- 过滤器：`wanyesea_ai_probe_models_classified`、`wanyesea_ai_probe_model_ids_for_capability`、`wanyesea_ai_relay_probe_merge_image_into_text_list`

## v1.1.1 (2026-05-22)

连接页「已连接」判定、AI 能力环境检测与厂商端点列表对齐实际可用性；新增 WordPress AI 界面临时汉化。

### 新增

- **界面汉化**（`03-ai-i18n.php` / `16-ai-i18n.php`）：在中文环境下为官方 `ai` 插件注入临时中文（PHP `gettext` + `wp.i18n`）；词条表 `includes/i18n/ai-zh-cn-strings.php` 已按 `ai` 插件源码提取并校对（约 449 条）；可用 `includes/i18n/build-ai-zh-cn.py` 在升级官方 AI 插件后重新生成；官方发布语言包后可关闭并删除相关文件

### 修复

- **设置 → 连接页仅显示「设置」、不显示「已连接」**：已启用 API 中转时，对 AI Client 校验用的 `GET /models` 延长 HTTP 超时（默认 45 秒），避免 WordPress 默认 5 秒导致 `isProviderConfigured` 失败；不伪造「已连接」状态
- **AI 能力区误报「未校验」**（SenseNova / NVIDIA 等实际可用）：环境检测改为打开设置页时在 `admin_enqueue_scripts` 生成并注入（原在 `after_setup_theme` 生成，早于自定义 Provider 注册）；统一经 `wanyesea_ai_is_provider_registry_configured()` 判定并先注入鉴权
- **图像生成环境误报「需配置密钥」**：SenseNova 等自定义出图在 Generate Image 可用时，设置页「AI 能力 → 图像生成」与真实能力对齐（`wanyesea_ai_is_image_generation_available_for_env`）
- **厂商端点检测列表**：仅列出已开启「API 中转」且该厂商已「启用中转」的项；「全部检测」同步；未启用中转的厂商不再出现
- **中转提示误导**：「已启用中转但无法连通」不再针对走官方端点的自定义 Connector（SenseNova / NVIDIA 等）

### 改进

- 新增过滤器 `wanyesea_ai_relay_models_validation_timeout`（秒，默认 45，范围 15–180）
- 环境检测说明：连接页「已连接」与「厂商端点 → 检测」判定标准差异

## v1.1.beta (2026-05-21)

接入多家模型后「Generate featured image」出图能力修复与就绪检测增强。

### 修复

- **写文章「Generate featured image」`unsupported_model`（Image prompt generation failed）**：编辑器出图流程不再向 Registry 写入空的仅文本 Connector；特色图提示词阶段用 `preferred_model_hint` 静态文本模型；出图厂商无可用文本模型时回退 DeepSeek 等已配置文本 Connector；执行 `ai/image-prompt-generation` 前预热 Registry
- **仅配置 SenseNova 时出图报 `No model with ID sensenova-u1-fast was found`**：`/models` 短路时先返回含出图模型的完整 fallback（不再对 SenseNova 只返回文本 hint）；执行 `ai/image-generation` 前预热 Registry 并解析 hint 模型
- **特色图已生成但 Alt 文本 `unsupported_model`**：为 SenseNova 静态模型声明 `text`+`image` 输入模态；`wpai_preferred_vision_models` 优先 `sensenova-6.7-flash-lite`；`ai/alt-text-generation` 前预热 Registry
- **SenseNova 出图 504 Gateway Time-out**：编辑器链路对 SenseNova 等已配置出图厂商的 `GET /models` 返回静态 JSON（不再真实探测）；`POST /v1/images/generations` 与 CDN 下载 HTTP 超时提升至 240s；出图 Ability PHP 时限 600s。若仍 504，需将 Nginx/PHP-FPM 的 `fastcgi_read_timeout` / `proxy_read_timeout` 调至 ≥300s（`sensenova-u1-fast` 信息图常需 1–3 分钟）
- **AI 设置页「Image Generation and Editing」模型下拉仅「— Default —」**：中转 `/models` 无 `output_modalities` 时按模型 ID 推断出图能力；`GET /ai/v1/providers?capability=image_generation` 合并已配置厂商的出图模型与 `wpai_preferred_image_models` 列表
- **写文章页出图 504 / unsupported_model**：特色图像链路仅屏蔽仅文本 Connector 的 `/models`；多厂商 + API 中转均允许探测（含自定义 Connector 中转 URL 改写）；每家出图厂商各保留有限模型回退；中转 `/models` 超时 28s
- **古腾堡 Quirks Mode 警告**：块编辑器下移除子比主题 `admin_footer` 的 `console.log` 性能输出（避免干扰编辑器文档模式）
- **Generate featured image** 接入多家模型后提示无出图 Provider：自动清除开发者模式中误选的仅文本厂商；已配置 Google / OpenAI / SenseNova 动态加入出图优先列表；SenseNova 在 `/models` 失败时使用静态出图元数据；有 API Key 即视为 Provider 已配置
- **Generate featured image** 提示 `Failed to generate prompt: 此响应不是合法的 JSON 响应`：缓存自定义厂商文本模型优先列表，避免每次 `ai/image-prompt-generation` 重复拉取多家 `/models` 导致 PHP 超时；延长 AI Ability 与 HTTP 默认超时

### 改进

- REST / 后台请求前提前注入 AI Client 鉴权（`wanyesea_ai_ensure_ai_client_auth`）
- 环境检测文案：提示开发者模式勿将仅文本厂商绑定到「图像生成」
- 文本模型优先列表：`/models` 不可用时回退 `preferred_model_hint`；限制并入列表的自定义模型数量

## v1.0.beta (2026-05-21)

WordPress 7.0 AI 连接、API Key 桥接、第三方 API 中转与自定义 Connector（含 SenseNova 出图）一体化配置。

### 新增

- 插件基础架构与子比主题 CSF 设置框架（分页：开始&使用、AI 连接、更新日志、备份&导入）
- 配置备份、恢复与导入（最多 20 条记录，含插件版本号）
- **AI 连接** 设置页：环境检测（AI 核心、AI Client、各 Provider）、厂商卡片与配置状态
- **API Key 桥接**（`Wanyesea_AI_Connectors`）：插件内填写密钥并同步至 WordPress Connectors；注入 PHP AI Client 鉴权；留空不修改、输入 `REMOVE` 清除
- **API 中转**（`Wanyesea_AI_Relay`）：总开关与各厂商中转；出站 URL 改写为 One API / New API 等 Base URL；中转域名加入 `wp_safe_remote` 白名单
- **自定义 Connector**（`Wanyesea_AI_Custom_Connectors`）：DeepSeek、Moonshot、智谱 AI、小米 MiMo、NVIDIA、**SenseNova**；注册至「设置 → 连接」与本插件双向同步 API Key
- **自定义 AI Provider**（`08-custom-ai-providers.php`）：注册至 WP AI Client 与 **工具 → Connector 审批**；OpenAI 兼容 `/models` 与 `chat/completions` 文本生成
- **文本生成适配**：动态发现 `/models` 模型列表；`wpai_preferred_text_models` 优先列表；环境区「文本生成」就绪检测
- **图像生成适配**：Google / OpenAI / SenseNova；`sensenova-u1-fast` 对接 `POST /v1/images/generations`；`wpai_preferred_image_models`；环境区「图像生成」就绪检测
- **Generate Image**：SenseNova 返回 CDN `url` 时自动下载并转为 inline `base64`；出图请求超时（SenseNova 180 秒，其它 90 秒）
- 后台交互（`wanyesea-ai-admin.js` / `wanyesea-ai-admin.css`）：中转总开关显隐、厂商卡片样式与 SenseNova 等品牌色

### 改进

- **设置 → 晚夜深秋-AI测试**：各厂商文本模型与图像能力真实调用测试页（`15-ai-test-lab.php`）；文本区与图像区卡片状态（模型选择、结果区）互不干扰
- **环境检测**：分为系统依赖、厂商端点、AI 能力；各厂商支持「检测」与「全部检测」，通过 `GET /models` 校验连通并列出文本/图像模型（厂商卡片内亦可检测，可使用未保存的 API Key）
- 设置表单集中于 `includes/options/02-ai-relay.php`；适配子比 CSF 与 `zib_admin_man` 样式
- 官方 Provider 环境状态为「插件已启用且 API Key 已配置」
- 全部厂商（含自定义 Connector）统一中转显隐与字段布局；各厂商默认官方 API 根地址
- 文本模型从 `/models` 动态获取，优先端点默认模型，兼容 `data` / `models` 等响应格式
- SenseNova 对齐 [platform.sensenova.cn/docs](https://platform.sensenova.cn/docs)；文本按 `output_modalities` 过滤；出图专用尺寸映射（16:9 默认 `2752x1536` 等）
- 小米 MiMo 对齐 [官方首次调用 API 文档](https://platform.xiaomimimo.com/docs/zh-CN/quick-start/first-api-call)：`https://api.xiaomimimo.com/v1`、`api-key` 请求头、默认模型 `mimo-v2.5-pro`
- **NVIDIA GLiNER-PII**（`nvidia/gliner-pii`）：按 NIM 规范发送纯字符串 `user` 消息；解析 `total_entities` / `entities` / `tagged_text` 为可读结果；测试页结构化展示；不参与写文章文本模型优先列表
- `Wanyesea_AI_Connectors` 鉴权合并读取 Connectors 选项中的密钥

### 修复

- 自定义 Connector 文本生成与 Connector 审批矩阵识别
- 自动通过 WordPress AI「Connector 审批」，避免 `The "deepseek" AI connector has not been approved for use by "WanYesea-AI/index.php"` 拦截出站请求
- 文本 `chat/completions` 与 `GET /models` 附带 `RequestOptions`，避免写文章生成标题等场景 WordPress HTTP 默认 5 秒导致 `cURL error 28`（如 SenseNova `token.sensenova.cn`）
- 出图请求附带 `RequestOptions`，避免 WordPress HTTP 默认 5 秒导致 `cURL error 28`
- Generate Image「No image data was generated」（SenseNova 仅 `url`、无 `b64_json`）
- SenseNova 出图模型 `parseResponseChoiceToCandidate` 缺少 `: Candidate` 返回类型，与 PHP AI Client 父类不兼容导致 Fatal error

### 开发者过滤器

- `wanyesea_ai_official_base_urls` / `wanyesea_ai_custom_official_base_urls` / `wanyesea_ai_relay_base_url` / `wanyesea_ai_rewritten_request_url`
- `wanyesea_ai_connect_provider_meta` / `wanyesea_ai_connect_provider_ids` / `wanyesea_ai_connector_api_key`
- `wanyesea_ai_custom_connectors` / `wanyesea_ai_custom_connector_api_key`
- `wanyesea_ai_provider_probe_timeout` / `wanyesea_ai_provider_probe_result` / `wanyesea_ai_relay_models_validation_timeout` / `wanyesea_ai_connect_endpoint_probe_provider_ids` / `wanyesea_ai_is_image_generation_available_for_env` / `wanyesea_ai_test_lab_image_timeout`
- `wanyesea_ai_text_generation_timeout` / `wanyesea_ai_text_generation_request_options`
- `wanyesea_ai_image_generation_timeout` / `wanyesea_ai_image_download_hosts`
- `wanyesea_ai_image_model_preference_per_provider_limit` / `wanyesea_ai_image_model_preference_total_limit`
- `wanyesea_ai_editor_image_flow_rest_routes` / `wanyesea_ai_editor_image_flow_text_model_limit` / `wanyesea_ai_editor_image_flow_relay_models_probe_timeout` / `wanyesea_ai_image_model_preference_per_provider_limit` / `wanyesea_ai_all_official_base_urls_for_relay`

### 说明

- 本版本为本地运行插件，不提供在线升级与远程授权
- 建议使用 WordPress 7.0 并启用官方 `ai` 与各 `ai-provider-for-*` 插件（仅配置 SenseNova 亦可完成 SenseNova 出图）
- DeepSeek、Moonshot 等自定义 Connector 仅用于文本；图像生成支持 Google、OpenAI、SenseNova
