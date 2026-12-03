# 流程：补件处理

## 1. 三条入口

| 入口 | 触发者 | 是否验签 | 是否自动通知会员 |
| --- | --- | --- | --- |
| 上游 `question` 回调 | 雅本 | 是 | 是 |
| 运营人工登记 | 员工 | 否（权限保护） | 是 |
| 会员提交回复 | 会员 | — | — |

## 2. 上游通知入库

```mermaid
sequenceDiagram
    participant Up as 雅本
    participant Cb as CallbackController
    participant V as Verifier
    participant M as MemberMaterialNoticeService
    participant Lock as 会员锁
    participant Link as YabandRemitMemberRepository
    participant Task as YabandMaterialRequestRepository
    participant Rem as MemberMaterialReminder
    participant Notice as MemberNotificationService
    participant DB as 数据库

    Up->>Cb: POST question 通知
    Cb->>V: verifies
    V-->>Cb: true
    Cb->>M: receive(data)
    M->>M: decodeUser 严格解析
    M->>Link: findByUid(uid)
    alt 未绑定
        M-->>Cb: 404
    end
    M->>Lock: get yaband-remit:kyc:memberId
    M->>DB: begin
    DB->>DB: users FOR UPDATE
    DB->>Link: findByUid 重查
    DB->>DB: 校验 member_closed_at 与 external_uid
    DB->>Task: register(qno, fields)
    DB->>Rem: send(task, mid)
    Rem->>Notice: send(request_id = uuid5, material_reference)
    DB-->>M: commit
    M->>Notice: refreshInbox
    M-->>Cb: success
    Cb-->>Up: 200 ok
```

### 2.1 解析校验

| 字段 | 规则 |
| --- | --- |
| `qno` | 非空 ≤200 |
| `q_description` | 非空 ≤65535 字节 |
| `timeout_at` | 整数 1–2147483647 |
| `user` | JSON 字符串 |
| `transaction` | JSON 字符串，解析后必须为 `[]` |
| `user.uid` | 非空 ≤64 |
| `user.external_uid` | 非空 ≤64 |

任一不符 → 422「补件通知内容不完整或格式不正确」。

### 2.2 会员锁内校验

| 校验 | 失败 |
| --- | --- |
| `users` 行锁 + 账号存在 | 404 |
| 绑定存在且 `member_id` 一致 | 404 |
| `member_closed_at` 为空 | 409 |
| 绑定 `external_uid` 为空或与通知一致 | 403 |

历史绑定可能没有 `external_uid`（早期数据），此时只按 UID 定位，不从通知反向写入。

### 2.3 任务落库

```php
$task = $tasks->register($data['qno'], [
    'member_id' => $member,
    'order_reference' => null,
    'instruction' => $data['q_description'],
    'deadline_at' => Carbon::createFromTimestampUTC($data['timeout_at']),
    'status' => $deadline->lte(now()) ? '6003' : '6001',
]);
```

`register()` 使用 `firstOrCreate(['question_id' => $qno])`。

回读比对 `question_id`、`member_id`、`instruction`、`deadline_at`，任一不符 → 409「补件问题编号已用于不同的任务」。

**相同 qno 不延长截止时间、不重开已关闭任务。**

## 3. 运营登记

`POST /admin/remittance/materials`

```mermaid
sequenceDiagram
    participant Staff
    participant C as MemberMaterialController
    participant S as MemberMaterialService
    participant Lock as 会员锁
    participant DB as 数据库

    Staff->>C: {member_id, order_reference?, question_id, instruction, deadline_at}
    C->>S: register(input)
    S->>Lock: get yaband-remit:kyc:memberId
    S->>DB: begin
    DB->>DB: users FOR UPDATE
    DB->>DB: 校验 member_closed_at
    DB->>DB: 校验绑定 uid 与订单归属
    DB->>DB: 校验 deadline_at > now
    DB->>DB: firstOrCreate 任务
    DB->>DB: 生成提醒消息
    DB-->>S: commit
    S->>S: refreshInbox
    S-->>C: 任务详情
```

额外校验：

| 校验 | 失败 |
| --- | --- |
| 会员已绑定上游 | 404 |
| `order_reference` 属于该会员 | 404 |
| `deadline_at` 晚于当前时间且 ≤2147483647 | 422 |
| `question_id` 未被其他任务占用 | 409 |

`order_reference` 允许为空（例如身份类补件不关联订单）。

## 4. 提醒去重

```php
$requestId = Uuid::uuid5(NAMESPACE_URL, json_encode(['yaband-question', $mid, $member, $questionId]));
```

| 场景 | 结果 |
| --- | --- |
| 回调与人工登记同一 qno | 只发一条消息 |
| 上游重复通知 | 只发一条消息 |
| 任务已关闭或过期 | 不发消息 |

消息内容：标题「需要补充资料」，正文「请查看补件要求，并在截止时间前提交。」，关联 `material_reference`。

## 5. 会员提交

```mermaid
sequenceDiagram
    participant App
    participant C as MemberMaterialController
    participant S as MemberMaterialService
    participant Lock as 补件锁
    participant Task as YabandMaterialRequestRepository
    participant Client as YabandRemitClient
    participant Up as 雅本 API
    participant DB as 数据库

    App->>C: POST multipart {reply, document?}
    C->>S: submit(member, reference, reply, file)
    S->>Lock: get yaband-remit:materials:reference
    S->>Task: find(reference, member)
    S->>S: 校验状态 6001 与截止时间
    S->>S: 签名器已绑定
    S->>S: 计算 submission_hash
    alt submission_id 为空
        S->>Task: reserve(task, hash)
    else 已有 submission_id
        S->>S: hash_equals 比对
        alt 不一致
            S-->>App: 409 请使用原回复和附件重试
        end
    end
    S->>Client: submitMaterials(submission_id, qno, reply, documents)
    Client->>Up: POST /api/materials/update
    Up-->>Client: qno_status_code
    Client->>Client: 校验 qno 与状态
    S->>Task: saveStatus
    S-->>App: 任务视图
```

### 5.1 附件处理

| 项 | 规则 |
| --- | --- |
| 大小 | ≤74KB（`max:74`，单位 KB） |
| 类型 | JPEG / PNG / PDF |
| 传输 | base64 编码后放入 `document[].attachment` |
| 持久化 | 不保存文件，只保存 `submission_id` 与 `submission_hash` |

### 5.2 幂等键

```
submission_id   = UUID（首次提交生成）
submission_hash = 回复 + 附件内容的摘要
```

| 场景 | 结果 |
| --- | --- |
| 首次提交 | 生成 id 与 hash，调用上游 |
| 重试且内容相同 | 复用 id 与 hash，可安全重试 |
| 重试但内容不同 | 409，要求原样重试 |
| 上游已确认但响应丢失 | 下次重试会再次调用（上游按 id 幂等） |

### 5.3 上游结果

| 上游返回 | 本地状态 | 响应 |
| --- | --- | --- |
| `qno_status_code='6002'` | `6002` | 200 |
| `qno_status_code='6003'` | `6003` | 409 已过期 |
| 错误码 `-1032` | `6003` | 409 已过期 |
| 错误码 `-1033` | `6002` | 409 已完成 |
| `qno` 不匹配 | 不变 | 502 待确认 |
| 其他错误 | 不变 | 503 |

## 6. 数据变化

| 表 | 时机 | 字段 |
| --- | --- | --- |
| `yaband_material_requests` | 通知/登记 | insert `reference`、`member_id`、`question_id`、`instruction`、`deadline_at`、`status` |
| `yaband_material_requests` | 首次提交 | `submission_id`、`submission_hash` |
| `yaband_material_requests` | 提交结果 | `status`、必要时清空 `submission_hash` |
| `member_notifications` | 任务创建 | insert（`material_reference`） |

## 7. 状态与展示

| 存储状态 | 条件 | 展示 | `can_submit` |
| --- | --- | --- | --- |
| `6001` | 未过期 | `6001` | `true` |
| `6001` | 已过期 | `6003` | `false` |
| `6002` | — | `6002` | `false` |
| `6003` | — | `6003` | `false` |

视图同时返回 `server_now`，客户端应使用服务器时间判断，避免本地时钟偏差。

## 8. 权限隔离

| 视图 | 返回字段 |
| --- | --- |
| 会员 | `reference`、`order_reference`、`instruction`、`deadline_at`、`status`、`can_submit`、`server_now` |
| 员工 | 上述 + `question_id`、`member_id` |

会员看不到 `question_id`（上游内部编号）。

## 9. 失败排查

| 现象 | 原因 |
| --- | --- |
| 回调 404 | UID 未绑定本地会员 |
| 回调 403 | `external_uid` 不匹配 |
| 回调 409 | 会员已注销或锁占用 |
| 登记 404 | 会员未完成开户，或订单不属于该会员 |
| 登记 409 | `question_id` 已被其他任务使用 |
| 提交 409 已关闭或过期 | `status != 6001` 或已过截止时间 |
| 提交 409 请使用原回复重试 | 内容与首次提交不同 |
| 提交 502 | 上游返回的 qno 与本地不一致 |
