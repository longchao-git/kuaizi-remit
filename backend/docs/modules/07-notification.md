# 站内消息与推送

## 1. 职责

- 保存并展示会员站内消息（系统消息、运营通知、工单回复、补件提醒、订单状态）。
- 通过 Reverb 广播「有变化」信号，让 App 增量刷新。
- 通过外部 UniPush 转发服务发送系统推送。
- 按计划向符合条件的会员发送首单汇款提醒。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Notification/MemberNotificationService` | 消息写入、读取、已读、广播 |
| `Service/Notification/MemberPushService` | 设备绑定、分发、投递 |
| `Service/Notification/PushReminderService` | 计划管理、到点执行 |
| `Jobs/SendMemberPush` | 队列任务 |
| `Repository/Notification/*` | 5 个仓储 |
| `Controller/Common/MemberNotificationController` | 会员消息接口 |
| `Controller/Common/MemberPushDeviceController` | 设备注册 |
| `Controller/Admin/Platform/PushReminderController` | 计划管理 |

## 3. 消息模型

`member_notifications` 一行是一条消息，`request_id` 为幂等键。

### 3.1 消息来源

| 来源 | `sender_id` | 关联字段 |
| --- | --- | --- |
| 员工个人通知 | 员工 ID | — |
| 工单回复 | 员工 ID | `support_ticket_id` |
| 订单状态变化 | `null` | `order_reference` |
| 补件提醒 | `null` | `material_reference` |
| 认证状态变化 | `null` | — |
| Push 提醒计划 | `null` | — |

### 3.2 写入（`send()`）

```
1. 若带 order_reference：orders->find(order, member) 必须存在，否则 404
2. 若带 material_reference：materials->find(material, member) 必须存在，否则 404
3. createOnce(strtolower(request_id), [...])
4. 回读比对：member_id / sender_id / support_ticket_id / order_reference /
   material_reference / title / body 任一不符 → 409「发送请求已用于其他消息」
5. 若 wasRecentlyCreated：
   a. broadcast 为 true 时 refreshInbox(member)
   b. push->enqueue(notice)
```

第 4 步是幂等安全的关键：防止攻击者用一个已存在的 `request_id` 覆盖他人消息内容。

### 3.3 已读（`markRead()`）

```php
$changed = $notices->markRead($member, $notice, $through);
// through=false: WHERE id = notice
// through=true:  WHERE id <= notice
```

- 先校验消息归属（`findOwned`）。
- 只有实际更新了行才广播。
- 返回最新 `unread_count`。

### 3.4 广播

```php
Broadcast::private('users.'.$member)->as('notifications.changed')->with([])->sendNow();
```

- 使用 `rescue()` 包裹：广播失败不影响业务事务。
- 只发信号不带正文，客户端收到后调用 `GET /app/notifications` 拉取。

## 4. 推送设备

### 4.1 注册（`register()`）

前置：推送功能已开启（否则 503）。

事务内（`attempts: 3`）：

```php
PersonalAccessToken::query()->lockForUpdate()->findOrFail($token);   // 会话行锁
$key = hash('sha256', $cid);
// 同一会话更换 cid 时删除旧记录
delete where token_id = token and client_hash != key
upsert([{client_hash, member_id, token_id, client_id: Crypt::encryptString($cid)}],
       uniqueBy: ['client_hash'], update: ['member_id','token_id','client_id','updated_at'])
```

`client_hash` 唯一保证同一 cid 只绑定一次；`token_id` 唯一保证一个会话只有一个设备。

### 4.2 有效设备判定（`active()`）

设备必须绑定在**有效会话**上：

| 条件 | 说明 |
| --- | --- |
| `tokenable_id = member` | 属于该会员 |
| `name != 'remit-test-sms'` | 测试会话永不接收推送 |
| `expires_at IS NULL OR expires_at > now` | 会话未过期 |
| 本地短信关闭时排除 `remit-local-sms` | 配置关闭即失效 |
| 本地登录邮箱不匹配时排除 `remit-local` | 配置关闭即失效 |

### 4.3 注销

`DELETE /app/notifications/device` 删除当前令牌对应记录，不影响其他设备。

## 5. 推送投递

### 5.1 分发（`enqueue()`）

```php
$this->database->afterCommit(fn () => rescue(fn () => $this->dispatchForNotice($notice)));
```

在事务提交后执行，避免消息回滚却已推送。

`dispatchForNotice()`：

```
1. send = reminderSends->forNotice(notice_id)     // 若该消息属于提醒计划
2. enabled = 推送配置是否完整
3. devices = enabled ? recipients(member) : []
4. 对每个设备：
   a. delivery = send ? reminderDeliveries->prepare(send.id, device.id, device.token_id) : null
   b. SendMemberPush::dispatch(member, notice, device, token, delivery)
      · 分发异常 → report + finishReminder(delivery, 'failed')
5. 若 send 非空：setPushStatus(processed | no_device | disabled)
6. 外层异常 → setPushStatus('dispatch_failed') 并重新抛出
```

### 5.2 投递（`deliver()`）

```
1. 若 delivery 非空且状态不是 preparing → 直接返回（幂等）
2. 推送关闭 → skipped
3. 查设备与消息；任一不存在、消息已读、消息超过 1 小时 → skipped
4. POST {url} with Bearer secret:
   { cid, notice_id, request_id: substr(sha256("notice:device:token"),0,32) }
5. 非 2xx 或 accepted !== true → 抛异常（触发队列重试）
6. 成功 → finishReminder(delivery, 'accepted')
```

`request_id` 是确定性的，转发服务可据此去重。

### 5.3 队列参数

| 参数 | 值 |
| --- | --- |
| 队列 | `member-push` |
| `tries` | 3 |
| `timeout` | 15s |
| `backoff` | 30s、120s |

最终失败时 `failed()` 回调把 delivery 置为 `failed`。

## 6. Push 提醒计划

### 6.1 计划字段

| 字段 | 说明 |
| --- | --- |
| `name` | 计划名（运营识别用） |
| `title` / `body` | 消息内容 |
| `send_time` | `HH:MM` |
| `timezone` | IANA 时区 |
| `status` | `draft` / `active` / `paused` |
| `active_from` | 启用时刻，用于判断是否已过首个时点 |

### 6.2 状态管理

| 操作 | 规则 |
| --- | --- |
| 新建 | 状态 `draft` |
| 编辑 | 仅非 `active` 计划可编辑（409） |
| 启用 | `status='active'`，`active_from=now()` |
| 暂停 | `status='paused'`，`active_from=null` |

重复启用/暂停是幂等的（状态未变则不写库）。

### 6.3 到点判定（`due()`）

```php
$local = now()->timezone($plan->timezone);
$slot  = $local->copy()->setTimeFromTimeString($plan->send_time);
if ($local < $slot) { $slot = $local->subDay()->setTimeFromTimeString($send_time); }

return $slot >= $plan->active_from
    && now() < $slot->copy()->utc()->addHour();
```

含义：取「最近一个已到达的发送时点」，要求它不早于启用时间，且当前时间在该时点后 1 小时内（防止停机后补发过期提醒）。

### 6.4 收件人筛选

`YabandRemitMemberRepository::reminderCandidates()`：

```sql
uid IS NOT NULL
AND statuses->kyc_status_code = '5004'      -- KYC 通过
AND statuses->remit_status_code = '4001'    -- 汇款开通
AND statuses->user_status_code = '1001'     -- 账户正常
AND member_id IN (SELECT id FROM users WHERE is_platform_staff = false)
AND member_id NOT IN (SELECT member_id FROM member_closure_requests
                      WHERE status IN ('pending','approved'))
```

即「已完成认证、未在注销流程中」的会员。

### 6.5 发送（`sendIfEligible()`）

事务内：

```
1. plans->lock(plan_id)，重新判定 due()
2. sends->memberIds(plan_id) 已包含该会员 → 跳过（每人每计划一次）
3. coupons->lockMember(member)                // 会员行锁
4. canReceiveFirstTransferReminder(member)    // 重查资格
5. orders->hasPaidOrPending(member) 为真 → 跳过（已有汇款，不再是首单）
6. notices->send(member, null, {title, body}, broadcast: false)
7. sends->create(plan, member, notice_id)
8. afterCommit → refreshInbox(member)
```

## 7. 关键规则

1. **消息先落库，再广播，再推送**：任一环节失败不影响前序。
2. **广播只发信号**：正文通过 HTTP 拉取，避免频道订阅者看到他人内容。
3. **推送是尽力而为**：失败重试 3 次后标记失败，不阻断业务。
4. **测试会话不推送**：`remit-test-sms` 永远排除。
5. **提醒每人每计划一次**：`(plan_id, member_id)` 唯一。
6. **过期不补发**：时点后超过 1 小时不再发送。

## 8. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 系统推送暂未开通 | 503 | 503 |
| 消息不存在 | 404 | 404 |
| 发送请求已用于其他消息 | 409 | 409 |
| 订单不存在（关联校验） | 404 | 404 |
| 补件任务不存在（关联校验） | 404 | 404 |
| 提醒计划不存在 | 404 | 404 |
| 请先暂停计划再编辑 | 409 | 409 |
