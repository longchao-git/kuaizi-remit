# 流程：账号注销

## 1. 四个阶段

```
① 会员提交 → ② 员工审核 → ③ 员工执行上游注销 → ④ 本地关闭
```

## 2. 全流程时序

```mermaid
sequenceDiagram
    participant App
    participant MC as MemberClosureService
    participant Staff
    participant EC as MemberClosureExecutionService
    participant Lock as 会员锁
    participant DB as 数据库
    participant Client as YabandRemitClient
    participant Up as 雅本 API
    participant Users as UserRepository

    App->>MC: POST /app/account/closures
    MC->>DB: 会员行锁 + 查最新申请
    alt 已有未拒绝申请
        MC-->>App: 返回原申请
    else
        MC->>DB: INSERT pending
        MC-->>App: 申请详情
    end

    Staff->>MC: PUT /admin/remittance/closures/{id}
    MC->>DB: 申请行锁 + 会员行锁
    MC->>DB: hasUnsettled 检查
    MC->>DB: UPDATE status approved 或 rejected
    MC-->>Staff: 审核结果

    Staff->>EC: POST /admin/remittance/closures/{id}/execute {confirm:true}
    EC->>Lock: get yaband-remit:kyc:memberId
    EC->>DB: prepare 事务
    DB->>DB: 申请行锁 + 会员行锁
    DB->>DB: 校验 approved、未结清、UID、测试账号
    DB->>DB: beginExecution processing + 固定 request_id
    EC->>Client: closeAccount(request_id, uid)
    Client->>Up: POST /api/kyc/close_account
    Up-->>Client: status inactive
    Client->>Client: 强校验 mid、type、status、uid
    EC->>DB: complete 事务
    DB->>DB: 复核状态、UID、资金
    DB->>Users: closeMember 关闭登录 + 撤销令牌
    DB->>DB: 更新绑定 statuses
    DB->>DB: completeExecution
    EC-->>Staff: 完成
```

## 3. 阶段①：会员提交

```mermaid
sequenceDiagram
    participant App
    participant C as MemberClosureController
    participant S as MemberClosureService
    participant Repo as MemberClosureRepository
    participant Coupon as RemittanceCouponRepository
    participant DB as 数据库

    App->>C: POST {reason?}
    C->>S: submit(member, reason)
    S->>DB: begin
    DB->>Coupon: lockMember(member)
    DB->>Repo: latest(member)
    alt latest 存在且 status != rejected
        DB-->>S: 原申请
        S-->>App: "已有一笔注销申请在处理中"
    else
        DB->>Repo: create(member, reason)
        DB-->>S: 新申请
        S-->>App: "注销申请已提交"
    end
```

限流 6/分钟。

## 4. 阶段②：审核

```mermaid
sequenceDiagram
    participant Staff
    participant C as Admin ClosureController
    participant S as MemberClosureService
    participant Repo as MemberClosureRepository
    participant Order as RemittanceOrderRepository
    participant Coupon as RemittanceCouponRepository

    Staff->>C: PUT {decision, note}
    C->>S: review(id, staff, decision, note)
    S->>Repo: lock(id)
    alt 不存在
        S-->>Staff: 404
    end
    alt status != pending
        S-->>Staff: 409
    end
    S->>Coupon: lockMember(member_id)
    alt decision = approved 且 hasUnsettled
        S-->>Staff: 409 会员仍有未结清订单
    end
    S->>Repo: review(row, staff, decision, note)
    S-->>Staff: 审核结果
```

**加锁顺序：申请行 → 会员行**，与执行阶段一致，避免死锁。

## 5. 阶段③：执行

### 5.1 锁

`yaband-remit:kyc:{memberId}`，75 秒，`get()` 立即失败。

与开户、IDV、资料提交、补件共用同一把锁，保证注销过程中不会发生上游身份变更。

### 5.2 `prepare()`（事务内）

| # | 校验 | 失败 |
| --- | --- | --- |
| 1 | 申请存在 | 404 |
| 2 | `status = 'approved'` | 409 |
| 3 | 会员存在 | 404 |
| 4 | 非专用测试账号 | 403 |
| 5 | `execution_status != 'completed'` | 幂等返回成功 |
| 6 | `hasUnsettled` 为假 | 409 |
| 7 | 有 UID 时签名器已绑定 | 503 |
| 8 | `execution_status = 'not_started'` 且 `execution_request_id = null` | 409 |

首次执行写入：

```
execution_status     = 'processing'
execution_request_id = 新 UUID（此后永不改变）
execution_uid        = 当前绑定 UID
execution_started_at = now
executed_by          = staff
execution_note       = '注销请求处理中'
```

### 5.3 上游调用

```php
if ($request->execution_uid !== null) {
    $this->client->closeAccount($request->execution_request_id, $request->execution_uid);
}
```

`closeAccount()` 强校验：

| 校验 | 失败 |
| --- | --- |
| 响应 UID 等于请求 UID | 抛异常 |
| 响应含 `mid` | 抛异常 |
| `type === 'kyc'` | 抛异常 |
| `strtolower(status) === 'inactive'` | 抛异常 |

**只把明确的 `inactive` 当作成功**，受理成功不算停用。

### 5.4 失败处理

```php
catch (YabandException) {
    $this->requests->markUncertain($id, '上游注销结果未确认，请使用核实结果，不要重复发起');
    return Result::fail('注销结果尚未确认，请核实结果后继续处理', 503);
}
```

`markUncertain` 只更新非 `completed` 的记录，不会覆盖已完成状态。

## 6. 阶段④：本地关闭

`complete()` 事务内：

| # | 校验 | 不满足 |
| --- | --- | --- |
| 1 | 申请与会员都能锁定 | 409 |
| 2 | `execution_request_id` 未变化 | 409 |
| 3 | 尚未完成 | 幂等返回 |
| 4 | `status = 'approved'` | `markUncertain` + 409 |
| 5 | 绑定 UID 未变 | 同上 |
| 6 | 无未结清订单 | 同上 |

通过后：

```php
$users->closeMember($member);      // member_closed_at = now + 删除所有令牌
$links->saveState($link, $uid, [
    ...$link->statuses,
    'user_status_code' => '1002',
    'remittance_enabled' => false,
    'can_start_idv' => false,
    'can_submit_profile' => false,
]);
$requests->completeExecution($row, '账号注销已完成，登录已关闭；历史业务记录保留');
```

## 7. 核实流程

```mermaid
sequenceDiagram
    participant Staff
    participant EC as MemberClosureExecutionService
    participant Client as YabandRemitClient
    participant Up as 雅本 API

    Staff->>EC: POST /verify
    EC->>EC: prepare(verify: true)
    Note over EC: 要求 execution_request_id 非空<br/>execution_uid 等于当前绑定
    EC->>EC: recordVerification 记录核实人
    EC->>Client: queryKyc(uid)
    Client->>Up: POST /api/kyc/query
    Up-->>Client: user_status_code
    alt user_status_code != 1002
        EC->>EC: markUncertain
        EC-->>Staff: 409 尚未确认已停用
    else 1002
        EC->>EC: complete 本地关闭
        EC-->>Staff: 完成
    end
```

核实**永不重发注销请求**。

## 8. 状态迁移表

| 当前 `execution_status` | `execute` | `verify` |
| --- | --- | --- |
| `not_started` | 允许 | 409 尚未执行 |
| `processing` | 409 已有请求 | 允许 |
| `pending_confirmation` | 409 已有请求 | 允许 |
| `completed` | 幂等返回成功 | 幂等返回成功 |

## 9. 注销生效范围

| 能力 | 生效时机 | 实现 |
| --- | --- | --- |
| 禁止登录 | 执行完成 | Sanctum 复验 `member_closed_at` |
| 令牌失效 | 执行完成 | 删除所有令牌 |
| 禁止下单 | 审核通过 | `reserve()` 检查 `closures->approved()` |
| 禁止发起认证 | 审核通过 | `start()` / `submitProfile()` 检查 |
| 禁止登记补件 | 执行完成 | `register()` 检查 `member_closed_at` |
| 不接收提醒 | 提交申请 | `reminderCandidates()` 排除 pending/approved |
| 历史数据 | 永久保留 | 不删除任何业务表 |

注意差异：**审核通过即阻止新业务**，但**登录关闭要等执行完成**。

## 10. 失败排查

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| 审核 409 未结清 | 存在退款中/退款失败/下发失败订单 | 先处理订单 |
| 执行 409 已有请求 | 已调用过上游 | 使用核实 |
| 执行 503 | 上游异常 | 等待后用核实 |
| 核实 409 尚未确认停用 | 上游仍是 active | 联系雅本 |
| 核实 409 绑定已变化 | 注销过程中重新开户 | 人工核对原请求 |
| 完成 409 待核对 | 本地资金或绑定与快照不一致 | 人工处理后再核实 |
