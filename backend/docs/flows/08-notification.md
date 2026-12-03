# 流程：消息与推送

## 1. 消息产生点

| 来源 | 触发 | `sender_id` | 关联 |
| --- | --- | --- | --- |
| 员工个人通知 | `POST /admin/remittance/members/{id}/notifications` | 员工 | — |
| 工单回复 | `SupportTicketService::update()` | 员工 | `support_ticket_id` |
| 订单状态 | `RemittanceOrderService::saveState()` | `null` | `order_reference` |
| 补件提醒 | `MemberMaterialReminder::send()` | `null` | `material_reference` |
| 认证结果 | `MemberKycService::syncState()` | `null` | — |
| Push 计划 | `PushReminderService::sendIfEligible()` | `null` | — |

## 2. 写入与通知时序

```mermaid
sequenceDiagram
    participant Biz as 业务服务
    participant N as MemberNotificationService
    participant Repo as MemberNotificationRepository
    participant DB as 数据库
    participant BC as Reverb
    participant Push as MemberPushService
    participant Q as 队列
    participant Job as SendMemberPush
    participant Bridge as UniPush 转发服务

    Biz->>N: send(member, staff, input)
    N->>N: 关联订单/补件归属校验
    N->>Repo: createOnce(request_id, attributes)
    Repo->>DB: createOrFirst member_notifications
    N->>N: 回读比对全部字段
    alt 字段不符
        N-->>Biz: 409
    end
    opt wasRecentlyCreated
        alt broadcast 为 true
            N->>BC: users.{member} notifications.changed
        end
        N->>Push: enqueue(notice)
        Push->>DB: afterCommit
        Push->>Q: dispatch SendMemberPush per device
    end
    N-->>Biz: 消息视图
```

## 3. 幂等键

`request_id` 由调用方提供或服务端生成：

| 来源 | `request_id` 生成方式 |
| --- | --- |
| 员工通知 | 请求体 `request_id`（客户端 UUID） |
| 工单回复 | 服务端 UUID |
| 订单状态 | 服务端 UUID |
| 认证结果 | 服务端 UUID |
| 补件提醒 | UUID v5（`yaband-question` + mid + member + qno） |
| Push 计划 | 服务端 UUID |

回读比对字段：`member_id`、`sender_id`、`support_ticket_id`、`order_reference`、`material_reference`、`title`、`body`。

任一不符说明该 `request_id` 已被其他请求使用 → 409。

## 4. 广播

```php
Broadcast::private('users.'.$member)->as('notifications.changed')->with([])->sendNow();
```

- 用 `rescue()` 包裹，广播失败不影响业务。
- 只发信号，不带正文。
- 客户端收到后调用 `GET /app/notifications`。

其他广播事件：

| 事件 | 频道 | 触发 |
| --- | --- | --- |
| `notifications.changed` | `users.{id}` | 新消息、标记已读 |
| `support.message` | `users.{id}` + `support.staff` | 新客服消息 |
| `support.read` | 对应端 | 已读推进 |
| `coupons.changed` | `users.{id}` | 首页弹窗券发放 |

## 5. 推送分发

### 5.1 设备筛选

```mermaid
sequenceDiagram
    participant P as MemberPushService
    participant D as MemberPushDeviceRepository
    participant T as personal_access_tokens
    participant S as MemberSessionService

    P->>P: enabled()
    alt 未开启
        P->>P: 不取设备
    else 已开启
        P->>D: recipients(member)
        D->>T: 有效会话子查询
        D-->>P: [{id, token_id}]
    end
    loop 每个设备
        P->>P: 准备 delivery（若属于提醒计划）
        P->>P: dispatch SendMemberPush
    end
    P->>P: setPushStatus
```

有效会话条件：

```
tokenable_id = member
AND name != 'remit-test-sms'
AND (expires_at IS NULL OR expires_at > now)
AND 本地短信关闭时 name != 'remit-local-sms'
AND 本地登录邮箱不匹配时 name != 'remit-local'
```

### 5.2 队列任务

```mermaid
sequenceDiagram
    participant Q as 队列 member-push
    participant Job as SendMemberPush
    participant P as MemberPushService
    participant D as MemberPushDeviceRepository
    participant N as MemberNotificationRepository
    participant B as UniPush 转发服务

    Q->>Job: handle
    Job->>P: deliver(member, notice, device, token, delivery)
    alt delivery 不是 preparing
        P-->>Job: 直接返回
    end
    alt 推送关闭
        P->>P: finishReminder skipped
    else
        P->>D: recipient(member, device, token)
        P->>N: findOwned(member, notice)
        alt 设备或消息不存在 / 已读 / 超过 1 小时
            P->>P: finishReminder skipped
        else
            P->>B: POST {cid, notice_id, request_id}
            alt 非 2xx 或 accepted != true
                P-->>Job: 抛异常（重试）
            else
                P->>P: finishReminder accepted
            end
        end
    end
```

### 5.3 转发请求

```http
POST {REMIT_PUSH_BRIDGE_URL}
Authorization: Bearer {REMIT_PUSH_BRIDGE_SECRET}
Content-Type: application/json

{
  "cid": "解密后的客户端标识",
  "notice_id": "123",
  "request_id": "sha256(notice:device:token) 前 32 位"
}
```

要求响应 `{"accepted": true}`。

`request_id` 确定性生成，转发服务可据此去重。

## 6. Push 提醒计划执行

```mermaid
sequenceDiagram
    participant Sched as 调度器
    participant Cmd as remit:send-due-reminders
    participant S as PushReminderService
    participant Plan as PushReminderPlanRepository
    participant Link as YabandRemitMemberRepository
    participant Order as RemittanceOrderRepository
    participant N as MemberNotificationService
    participant Send as PushReminderSendRepository

    Sched->>Cmd: 每分钟
    Cmd->>S: runDue()
    S->>Plan: active()
    loop 每个启用计划
        S->>S: due(plan, now)
        alt 未到点
            S->>S: continue
        else 到点
            S->>Link: eligibleForFirstTransferReminder(已发送会员)
            loop 每个候选
                S->>S: sendIfEligible
            end
        end
    end
    S-->>Cmd: 发送数量
```

`sendIfEligible()` 事务内：

```
1. plans->lock(plan_id) 并重新 due
2. sends->memberIds(plan_id) 已含该会员 → false
3. coupons->lockMember(member)
4. canReceiveFirstTransferReminder(member) → 否 → false
5. orders->hasPaidOrPending(member) → 是 → false
6. notices->send(..., broadcast: false)
7. sends->create(plan, member, notice_id)
8. afterCommit → refreshInbox
```

## 7. 数据变化

| 表 | 操作 | 说明 |
| --- | --- | --- |
| `member_notifications` | insert | 消息主体 |
| `member_notifications` | update `read_at` | 已读 |
| `member_push_devices` | upsert / delete | 设备绑定 |
| `push_reminder_sends` | insert + update `push_status` | 计划发送记录 |
| `push_reminder_deliveries` | insert + update `status` | 每设备投递记录 |

## 8. 时序保证

| 保证 | 实现 |
| --- | --- |
| 消息先落库再通知 | 事务提交后才广播与入队 |
| 推送在事务提交后 | `afterCommit` |
| 投递幂等 | delivery 状态检查 + `request_id` |
| 设备与会话一对一 | `token_id` 唯一 |
| 同一 cid 只绑定一次 | `client_hash` 唯一 |
| 每计划每人一次 | `(plan_id, member_id)` 唯一 |

## 9. 失败处理

| 失败点 | 影响 | 处理 |
| --- | --- | --- |
| 广播失败 | 客户端不实时刷新 | `rescue` 忽略，下次拉取时补齐 |
| 入队失败 | 无推送 | 记录 `dispatch_failed` |
| 转发服务 5xx | 该设备无推送 | 队列重试 3 次（30s、120s） |
| 重试耗尽 | 该设备无推送 | `failed()` 标记 `failed` |
| 设备失效 | 无推送 | `skipped`，不重试 |

## 10. 排障

| 现象 | 检查 |
| --- | --- |
| 有站内消息但无推送 | `REMIT_PUSH_ENABLED`、URL、SECRET |
| 推送全部 `skipped` | 设备已解绑、消息已读、或超过 1 小时 |
| `no_device` | 会员未注册设备或会话已过期 |
| `dispatch_failed` | 队列不可用或序列化异常 |
| 提醒计划不执行 | `status=active`、`active_from` 非空、当前时间在时点后 1 小时内 |
| 同一会员收到多条提醒 | 检查 `(plan_id, member_id)` 唯一约束是否被绕过 |
