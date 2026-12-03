# 实名认证与补件

## 1. 职责

- 在雅本创建汇款用户并绑定 UID。
- 驱动身份验证（IDV）流程，提交身份资料。
- 缓存并同步 KYC 状态，按状态变化发送站内消息。
- 接收、登记、提交补件（question）任务。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Remittance/Yaband/MemberKycService` | 开户、IDV、资料提交、状态查询与同步 |
| `Service/Remittance/Yaband/MemberMaterialService` | 补件任务查询、登记、提交 |
| `Service/Remittance/Yaband/MemberMaterialNoticeService` | 处理上游 `question` 回调 |
| `Service/Remittance/Yaband/MemberMaterialReminder` | 生成补件站内提醒 |
| `Service/Remittance/Yaband/YabandKycStatus` | 状态解析与固定引导文案 |
| `Repository/Remittance/YabandRemitMemberRepository` | 身份绑定读写 |
| `Repository/Remittance/YabandMaterialRequestRepository` | 补件任务读写 |
| `Controller/Common/MemberKycController` | 会员认证接口 |
| `Controller/Common/MemberMaterialController` | 补件接口（会员 + 员工） |

## 3. 身份绑定表

`yaband_remit_members` 一行对应一个会员：

| 字段 | 生命周期 |
| --- | --- |
| `create_request_id` | 首次 `getOrCreate()` 生成 UUID，此后**永不改变**，作为开户幂等键 |
| `external_uid` | 首次开户前写入 `{prefix}-{memberId}`，之后不再修改 |
| `uid` | 开户成功后写入，唯一 |
| `statuses` | 每次查询/回调后覆盖为最新快照 |

`getOrCreate()` 使用 `firstOrCreate(['member_id' => $member], ['create_request_id' => uuid])`，并发安全。

## 4. 开户流程（`start()`）

前置校验（任一失败返回 503 / 409）：

| 校验 | 失败结果 |
| --- | --- |
| `YABAND_REMIT_EXTERNAL_UID_PREFIX` 匹配 `^[A-Za-z0-9_-]{1,40}$` | 503 身份验证暂未开放 |
| `KYC_REDIRECT_URL` / `KYC_NOTIFY_URL` 是 HTTPS、≤200、无凭据 | 同上 |
| 有手机号，或邮箱合法且 ≤64 | 409 请使用有效的联系方式 |
| `YabandRemitSigner` 已绑定 | 503 |
| 未通过注销审核 | 409 账号正在注销 |

在会员锁 `yaband-remit:kyc:{memberId}`（75s，`block(3)`）内：

```
1. getOrCreate() 取得绑定
2. 若 uid 为空：
   a. rememberExternalUid(link, "{prefix}-{memberId}")
   b. client->createMember(create_request_id, notify_url, {external_uid, phone|email})
   c. saveState(link, uid, null)
3. client->queryKyc(uuid, uid) 刷新状态
4. 若 !can_start_idv → 409
5. client->startIdv(uuid, uid, redirect, notify) → 返回 URL
```

联系方式选择：有 `phone_e164` 用 `phone`，否则用 `email`。

`createMember()` 会核对响应中的 `user.uid` 与 `user.external_uid`；`startIdv()` 会核对响应 UID 并校验返回 URL 为 HTTPS。

## 5. 资料提交（`submitProfile()`）

前置：`KYC_NOTIFY_URL` 有效，未通过注销审核，已有 `uid`。

在会员锁内：

1. `queryKyc()` 刷新状态。
2. 若 `!can_submit_profile` → 409「当前状态无法提交认证资料」。
3. `submitProfile(uuid, uid, notify, $profile)`。
4. 核对响应 `uid`。
5. `YabandKycStatus::fromQuery($result)` 解析新状态并 `syncState()`。

提交的字段（Controller 校验后原样透传）：

```
first_name, last_name, nationality, id_type, id_number,
expiry_date, birthday, gender, address{country,address_line1,address_line2,post_code,city}
```

`expiry_date` 必须 ≥ 今天，`birthday` 必须早于今天。`address_line2` 为 `null` 时该键被移除。

## 6. 状态同步与通知（`syncState()`）

```
before = link.statuses ?? []
notice = 命中以下任一：
  · before.kyc_passed === false 且 新状态 kyc_passed === true
        → ['身份认证已通过', '可在身份认证页面查看最新状态。']
  · before 不需要更新资料 且 新状态需要更新资料
        → ['请更新身份认证资料', '请在身份认证页面重新完成身份验证。']
  · 其他 → null
```

事务内：保存 `statuses`；若有通知则写 `member_notifications`（`broadcast: false`）。
事务外：若有通知则广播 `notifications.changed`。

**同一状态重复查询不会重复发消息**，因为判定基于「前后状态差异」。

「需要更新资料」的判定：`kyc_status_code=5003 && remit_status_code=4002 && idv_status_code=2002`。

## 7. 补件任务

### 7.1 任务来源

| 来源 | 入口 | 是否校验签名 |
| --- | --- | --- |
| 上游 `question` 回调 | `YabandRemitCallbackController` → `MemberMaterialNoticeService::receive()` | 是 |
| 运营人工登记 | `POST /admin/remittance/materials` → `MemberMaterialService::register()` | 否（员工权限保护） |

两种来源共用 `question_id` 唯一约束，`register()` 使用 `firstOrCreate`。

### 7.2 回调处理（`receive()`）

先由 Controller 验签并核对 `mid`，然后：

1. `decodeUser()` 严格校验：
   - `qno` 为非空字符串 ≤200
   - `q_description` 非空 ≤65535 字节
   - `timeout_at` 为整数，1–2147483647
   - `user`、`transaction` 必须是 **JSON 字符串**
   - `user` 解析后含有效 `uid`、`external_uid`
   - `transaction` 解析后必须是空数组
2. `findByUid(uid)` 定位绑定，找不到 → 404。
3. 会员锁内（75s，`get()` 立即失败）：
   - `lockMember()` 加会员行锁
   - 重查绑定，核对 `member_id`
   - `member_closed_at` 非空 → 409
   - 若绑定已有 `external_uid` 且与通知不一致 → 403
   - `register(qno, {...})` 保存任务；若已存在且字段完全一致则复用
   - 状态：`deadline_at <= now ? '6003' : '6001'`
   - `MemberMaterialReminder::send()` 生成站内提醒
4. 成功则广播 `notifications.changed`。

### 7.3 提醒去重

`MemberMaterialReminder::send()`：

```php
$requestId = Uuid::uuid5(NAMESPACE_URL, json_encode(['yaband-question', $mid, $member, $questionId]));
```

UUID v5 保证同一 `(mid, member, qno)` 永远生成同一 `request_id`，因此：

- 人工登记与异步通知不会重复发消息。
- 上游重发通知不会重复发消息。

提醒内容：标题「需要补充资料」，正文「请查看补件要求，并在截止时间前提交。」，关联 `material_reference`。

### 7.4 会员提交（`submit()`）

前置校验：

| 校验 | 结果 |
| --- | --- |
| 任务属于本人 | 404 |
| `status = '6001'` 且未过期 | 否则 409 已关闭或过期 |
| 签名器已绑定 | 否则 503 |
| 附件 ≤74KB，类型 JPEG/PNG/PDF | 校验失败 |

提交流程（锁 `yaband-remit:materials:{reference}`，45s）：

1. 计算内容摘要 `submission_hash`。
2. 若 `submission_id` 为空则 `reserve()` 生成 UUID 并保存摘要。
3. 若已有 `submission_id` 且摘要不同 → 409「上次提交结果未确认，请使用原回复和附件重试」。
4. 附件转为 base64，随 `documents` 一起提交。
5. 上游响应校验：`qno` 必须等于本地 `question_id`，`qno_status_code` ∈ `6002`、`6003`。
6. 保存状态；`6003` 时清空 `submission_hash`。

上游错误映射：`-1032` → `6003`，`-1033` → `6002`。

### 7.5 状态展示

`present()` 会把「`6001` 且已过期」显示为 `6003`，并返回 `can_submit` 与 `server_now`，让客户端用服务器时间判断，而不是本地时钟。

员工视图额外返回 `question_id` 与 `member_id`；会员视图不返回 `question_id`（避免暴露上游编号）。

## 8. 关键规则

1. **会员锁统一**：开户、IDV、资料提交、补件登记、补件回调、注销执行共用 `yaband-remit:kyc:{memberId}`，防止并发身份变更。
2. **不信任旧快照**：下单前必须重新查询 KYC，不能仅依赖 `statuses` 里的历史值。
3. **不转发上游自由文本**：`guidance` 与错误提示都是固定话术。
4. **不回填猜测数据**：`external_uid` 只在开户前写入一次，历史绑定允许为空。
5. **补件不创建身份或订单**：回调只能定位已绑定会员，`order_reference` 固定为 `null`。

## 9. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 身份验证未开放（配置缺失） | 503 | 503 |
| 账号正在注销 | 409 | 409 |
| 当前状态无法发起 IDV / 提交资料 | 409 | 409 |
| 请先完成身份认证并开通汇款 | 409 | 409 |
| 上游返回 UID 不匹配 | 502 | 502 |
| 补件任务不存在 | 404 | 404 |
| 补件已关闭或过期 | 409 | 409 |
| 补件内容与上次不一致 | 409 | 409 |
| 补件结果待确认 | 502 | 502 |
