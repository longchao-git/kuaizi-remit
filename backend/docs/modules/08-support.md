# 客服

包含两个独立子系统：**实时会话**（support_messages）与**工单**（support_tickets）。

## 1. 实时会话

### 1.1 职责

- 会员与客服双向消息，按会员维度组织会话。
- 断线后增量补收，不丢消息。
- 分别记录会员侧与客服侧的已读进度。

### 1.2 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Support/SupportMessageService` | 历史、发送、已读、会话列表 |
| `Repository/Support/SupportMessageRepository` | 消息与游标读写 |
| `Controller/Common/SupportMessageController` | 会员与员工共用入口 |

### 1.3 数据模型

`support_messages`：

- `sender_id == member_id` → 会员消息；否则客服消息。
- `(member_id, sender_id, client_id)` 唯一 → 客户端重发幂等。
- 无 `updated_at`，消息不可编辑。

`support_read_cursors`：`(member_id, side)` 主键，`last_read_id` 单调递增。

### 1.4 发送（`send()`）

```php
transaction(fn () => createOnce(member, sender, strtolower(client_id), body), attempts: 3)
```

`createOnce()` 内部先 `users` 行锁：

```php
DB::table('users')->where('id', $memberId)->lockForUpdate()->first(['id']);
return createOrFirst(['member_id','sender_id','client_id'], ['body' => $body]);
```

行锁的作用：同一会话串行写入，避免较小 ID 的消息晚于较大 ID 提交，导致增量拉取（`id > after_id`）漏消息。

回读比对 `body`：不一致返回 409「同一消息编号不能提交不同内容」。

新消息广播两个频道：

```php
Broadcast::private('users.'.$memberId)->as('support.message')->with(['member_id'=>..., 'message_id'=>...]);
Broadcast::private('support.staff')->as('support.message')->with([]);
```

### 1.5 历史（`history()`）

| 场景 | 查询 |
| --- | --- |
| 带 `after_id` | `id > after_id ORDER BY id ASC LIMIT 51` |
| 不带 | `ORDER BY id DESC LIMIT 50`，再反转为升序 |

响应：

```json
{
  "list": [...],
  "next_after_id": 42,
  "has_more": true
}
```

`has_more` 通过多取 1 条判断（51 或 50 条上限）。

### 1.6 已读（`read()`）

```
1. belongsToMember(member, messageId) 否则 404
2. advanceRead(member, side, messageId)：
   · 尝试 insertOrIgnore（首次）
   · 已存在则 UPDATE ... WHERE last_read_id < messageId
3. 只有实际推进才广播 support.read
4. 返回该侧最新 unread_count
```

`advanceRead` 的条件更新保证**旧请求和重复请求都不会回退进度**。

### 1.7 未读数

```sql
SELECT COUNT(*) FROM support_messages
WHERE member_id = ?
  AND sender_id != member_id            -- 会员侧：统计客服消息
  AND id > COALESCE((SELECT last_read_id FROM support_read_cursors WHERE ...), 0)
```

客服侧把 `!=` 换成 `=`（统计会员消息）。游标不存在时视为 0。

### 1.8 会话列表（`conversations()`）

```sql
latest = SELECT member_id, MAX(id) AS message_id FROM support_messages GROUP BY member_id

unread = SELECT incoming.member_id, COUNT(*) AS unread_count
         FROM support_messages incoming
         LEFT JOIN support_read_cursors cursors
                ON cursors.member_id = incoming.member_id AND cursors.side = 'staff'
         WHERE incoming.sender_id = incoming.member_id
           AND incoming.id > COALESCE(cursors.last_read_id, 0)
         GROUP BY incoming.member_id

SELECT support_messages.*, users.name AS member_name, unread.unread_count
FROM support_messages
JOIN latest ON latest.message_id = support_messages.id
JOIN users ON users.id = latest.member_id
LEFT JOIN unread ON unread.member_id = latest.member_id
WHERE users.is_platform_staff = false
ORDER BY support_messages.id DESC
```

`unread_only=true` 时增加 `unread.unread_count IS NOT NULL`。

### 1.9 权限

`SupportMessageController::resolveMember()`：

| 路由 | 规则 |
| --- | --- |
| `support.member.*` | 要求非员工、非 `platform` 令牌；`memberId = 当前用户` |
| `admin.support.*` | 要求 `remit:support:reply`；`member` 路由参数必须是非员工用户 |

## 2. 工单

### 2.1 职责

- 会员针对具体问题（可关联订单）提交工单。
- 客服回复并推进状态，支持乐观锁防止覆盖。
- 每次回复生成站内通知。

### 2.2 状态

| 状态 | 含义 |
| --- | --- |
| `open` | 会员刚提交 |
| `processing` | 客服处理中 |
| `resolved` | 已解决 |

允许的迁移：`open → processing`、`open → resolved`、`processing → resolved`。

禁止：`resolved` 再变更；回退到 `open`。

### 2.3 创建（`create()`）

```
1. 若带 order_reference：orders->find(order, member) 必须存在，否则 404
2. createOnce(member, strtolower(client_id), subject, body, reference)
3. 回读比对 subject / body / order_reference，不符 → 409
```

新工单 `status='open'`、`version=0`。

### 2.4 回复（`update()`）

事务内：

```
1. tickets->find(id, lock: true)                     // 行锁
2. 幂等检查：findUpdate(ticket, client_id)
   · 已存在：核对 staff_id / reply / status / version+1，全部一致返回当前详情
   · 不一致 → 409「此提交编号已用于其他处理记录」
3. 乐观锁：ticket.version 必须等于请求 version，否则 409「工单已更新，请刷新后再提交」
4. 状态校验：当前不是 resolved，且目标不是 open
5. tickets->update()：
   · ticket.status = 目标状态，ticket.version += 1
   · 插入 support_ticket_updates(version = 新版本)
6. notices->send(member, staff, {
       title: "客服工单 #{id} · {已解决|处理中}",
       body: "客服已回复，请在「客服工单」查看详情。",
       support_ticket_id: id,
   }, broadcast: false)
7. 通知写入失败则抛异常回滚
事务外：refreshInbox(member)
```

**幂等与乐观锁的组合**：先用 `client_id` 判重（同一请求重试返回成功），再用 `version` 防止不同请求覆盖。

### 2.5 视图

列表项：`{id, subject, status, order_reference, version, created_at}`（员工额外 `member_id`）。

详情额外：`body`、`updates[{version, status, reply, created_at}]`。

## 3. 两个子系统的区别

| 维度 | 实时会话 | 工单 |
| --- | --- | --- |
| 用途 | 即时沟通 | 需要跟踪的问题 |
| 结构 | 扁平消息流 | 主帖 + 版本化回复 |
| 状态 | 无 | `open` / `processing` / `resolved` |
| 并发 | 行锁保证顺序 | 行锁 + 版本号 |
| 幂等 | `client_id` | `client_id` + `version` |
| 通知 | 广播信号 | 站内消息 + 广播 |
| 关联订单 | 不支持 | 支持 |

## 4. 关键规则

1. **消息顺序**：写入前锁会员行，保证 ID 单调。
2. **游标只进不退**：`advanceRead` 用条件更新。
3. **广播只发信号**：正文通过 HTTP 拉取。
4. **员工回复必产生通知**：通知写入与工单更新同事务。
5. **员工与会员视图隔离**：会员看不到 `member_id`。
6. **员工账号不能作为会话主体**：`resolveMember` 拒绝员工。

## 5. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 客服消息不存在 | 404 | 404 |
| 同一消息编号不能提交不同内容 | 409 | 409 |
| 工单不存在 | 404 | 404 |
| 此提交编号已用于其他工单 / 处理记录 | 409 | 409 |
| 工单已更新，请刷新 | 409 | 409 |
| 当前工单状态不允许此操作 | 409 | 409 |
| 订单不存在 | 404 | 404 |
| 无客服权限 | 403 | 403 |
