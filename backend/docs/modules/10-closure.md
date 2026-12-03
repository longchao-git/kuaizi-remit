# 账号注销

## 1. 职责

- 接收会员注销申请。
- 员工审核（通过 / 拒绝），审核时校验资金结清。
- 员工单独执行上游注销，结果未知时只能「核实」不能重发。
- 注销完成后关闭本地登录，保留全部历史业务记录。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Remittance/MemberClosureService` | 提交、审核、格式化 |
| `Service/Remittance/MemberClosureExecutionService` | 执行、核实、本地关闭 |
| `Repository/Remittance/MemberClosureRepository` | 申请读写与状态迁移 |
| `Repository/System/UserRepository` | 会员行锁、关闭登录、撤销令牌 |
| `Controller/Common/MemberClosureController` | 会员接口 |
| `Controller/Admin/Platform/MemberClosureController` | 后台接口 |

## 3. 两阶段设计

注销被拆成**审核**与**执行**两个独立动作，理由：

- 审核是本地业务判断（资金是否结清），可回退（拒绝后可重新申请）。
- 执行是不可逆的上游操作，需要独立的确认与幂等控制。

```
会员提交 ──> pending ──审核通过──> approved ──执行──> 上游停用 ──> 本地关闭
                  │
                  └──审核拒绝──> rejected
```

## 4. 会员提交（`submit()`）

事务内：

```
1. coupons->lockMember(member)                // 会员行锁
2. latest(member)
3. 若最新申请 status != 'rejected' → 直接返回该申请（"已有一笔注销申请在处理中"）
4. 否则 create(member, reason) status='pending'
```

- 会员同时只有一笔有效申请。
- 被拒绝后可以重新提交（新建一行）。
- 请求体：`{reason?: string ≤300}`。

## 5. 审核（`review()`）

事务内：

```
1. requests->lock(id)                          // 申请行锁
2. 不存在 → 404
3. status != 'pending' → 409「这笔申请已处理，请刷新列表」
4. lockMember(member_id)                       // 会员行锁（顺序：申请 → 会员）
5. 若 decision = 'approved' 且 hasUnsettled(member) → 409
6. review(row, staff, decision, note)
```

`note` 必填（≤300），会展示给会员。

资金门禁口径（`hasUnsettled()`）：

```sql
refund_code NOT IN ('00','04')
OR (refund_code = '00'
    AND income_code NOT IN ('05','06','07','08')
    AND (income_code != '00' OR outgoing_code != '05'))
```

即：除「已退款」和「付款确认失败且无退款」之外的所有状态都算未结清，包括退款中、退款失败、下发失败待退款。

## 6. 执行（`execute()`）

### 6.1 锁

`yaband-remit:kyc:{memberId}`（75s，`get()` 立即失败 → 409）。与开户、IDV、资料提交、补件共用同一把锁，防止注销过程中发生身份变更。

### 6.2 `prepare()`（事务内）

```
1. requests->lock(id)
2. status != 'approved' → 409「只有审核通过的申请可以执行或核实注销」
3. lockMember(member_id)
4. TestSmsLogin::allowsMember(member) → 403「专用回归测试账号不执行注销」
5. execution_status == 'completed' → 直接返回成功
6. hasUnsettled(member) → 409「会员仍有未结清订单」
7. uid = links->findFor(member)?->uid
8. 若 uid 非空但签名器未绑定 → 503「雅本注销通道尚未配置」
9. 首次执行：
   · execution_status 必须为 'not_started' 且 execution_request_id 为 null
   · beginExecution(row, staff, uid)
     → execution_status='processing'
     → execution_request_id = 新 UUID（固定）
     → execution_uid = 当前 uid
     → execution_started_at = now
     → executed_by = staff
     → execution_note = '注销请求处理中'
```

### 6.3 上游调用（事务外）

```php
if ($request->execution_uid !== null) {
    $client->closeAccount($request->execution_request_id, $request->execution_uid);
}
```

`closeAccount()` 的强校验：

- 响应必须带 `mid`，且等于配置值。
- `type` 必须为 `kyc`。
- `status` 必须为字符串且小写等于 `inactive`。
- 响应 UID 必须等于请求 UID。

任何一项不满足都抛 `YabandException`。

### 6.4 失败处理

捕获 `YabandException` → `markUncertain(id, '上游注销结果未确认，请使用核实结果，不要重复发起')`，`execution_status` 置为 `pending_confirmation`，返回 503。

### 6.5 本地关闭（`complete()`，事务内）

```
1. requests->lock(id)
2. lockMember(member_id)
3. 记录或请求编号已变化 → 409
4. 已完成 → 幂等返回成功
5. 复核：status 仍为 approved、uid 未变、无未结清订单
   · 任一不满足 → markUncertain + 409
6. users->closeMember(member)：
   · member_closed_at = now（保留原值）
   · 删除该会员所有令牌
7. 更新绑定 statuses：
   user_status_code='1002', remittance_enabled=false,
   can_start_idv=false, can_submit_profile=false
8. completeExecution(row, '账号注销已完成，登录已关闭；历史业务记录保留')
```

## 7. 核实（`verify()`）

与执行共用 `withMemberLock` 与 `prepare()`，差异：

| 项 | execute | verify |
| --- | --- | --- |
| 前置要求 | `execution_status='not_started'` | `execution_request_id` 非空 |
| UID 校验 | 记录当前 uid | `execution_uid` 必须等于当前 uid，否则 409 |
| 上游动作 | `closeAccount()` | `queryKyc()` |
| 成功条件 | 响应 `status=inactive` | `user_status_code = '1002'` |
| 记录 | 不写 `last_checked_*` | `recordVerification()` 写 `last_checked_at/by` |
| 失败 | `pending_confirmation` | `pending_confirmation` |

核实**永不重发注销请求**，只查询状态。

## 8. 注销后的系统行为

| 行为 | 实现 |
| --- | --- |
| 禁止登录 | Sanctum 复验闭包拒绝 `member_closed_at != null` |
| 令牌立即失效 | `closeMember()` 删除所有令牌 |
| 禁止下单 | `MemberCheckoutService::reserve()` 检查 `closures->approved()` |
| 禁止发起认证 | `MemberKycService::start()` / `submitProfile()` 检查 `closures->approved()` |
| 禁止补件 | `MemberMaterialService::register()` 检查 `member_closed_at` |
| 禁止创建新会话 | `MemberSessionService::start()` 在会员行锁内重查 |
| 不接收提醒 | `reminderCandidates()` 排除 pending/approved 申请 |
| 历史数据保留 | 订单、消息、工单、对账记录均不删除 |

注意：**审核通过（approved）就立即阻止新业务**，不必等到执行完成。

## 9. 关键规则

1. **加锁顺序固定**：申请行 → 会员行，避免与审核、执行互相死锁。
2. **执行请求编号固定**：`execution_request_id` 首次生成后不再改变，上游可据此去重。
3. **不确定即停**：任何上游异常都进入 `pending_confirmation`，等待人工核实。
4. **资金门禁双重检查**：审核时一次、执行前一次、完成前再一次。
5. **注销不可逆**：`member_closed_at` 一旦写入不提供恢复接口。
6. **测试账号豁免**：专用回归测试账号拒绝注销，避免联调数据丢失。

## 10. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 注销申请不存在 | 404 | 404 |
| 这笔申请已处理 | 409 | 409 |
| 会员仍有未结清订单 | 409 | 409 |
| 只有审核通过的申请可以执行 | 409 | 409 |
| 已有注销请求，请使用核实结果 | 409 | 409 |
| 尚未执行注销，无法核实 | 409 | 409 |
| 会员上游绑定已变化 | 409 | 409 |
| 尚未确认雅本账号已停用 | 409 | 409 |
| 上游结果未确认 | 503 | 503 |
| 雅本注销通道尚未配置 | 503 | 503 |
| 测试账号不执行注销 | 403 | 403 |
