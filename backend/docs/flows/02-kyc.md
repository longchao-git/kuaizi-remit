# 流程：实名认证

## 1. 触发

会员在 App 进入「身份认证」页面，依次调用三个接口：查询状态 → 发起 IDV → 提交资料。

## 2. 整体时序

```mermaid
sequenceDiagram
    participant App
    participant KYC as MemberKycService
    participant Lock as 缓存锁
    participant Link as YabandRemitMemberRepository
    participant Client as YabandRemitClient
    participant Up as 雅本 API
    participant Notice as MemberNotificationService
    participant DB as 数据库

    App->>KYC: GET /app/kyc/status
    KYC->>Lock: lock yaband-remit:kyc:memberId
    KYC->>Link: findFor(member)
    alt 未开户
        KYC-->>App: {registered: false}
    else 已开户
        KYC->>Client: queryKyc(uuid, uid)
        Client->>Up: POST /api/kyc/query
        Up-->>Client: 状态码
        Client->>Client: assertResponseUser
        KYC->>Notice: syncState 比较前后状态
        Notice->>DB: INSERT member_notifications（有变化时）
        KYC-->>App: {registered: true, 状态码, guidance}
    end
```

## 3. 发起 IDV（`POST /app/kyc/idv`）

### 3.1 前置校验（锁外）

| 校验 | 失败 |
| --- | --- |
| `EXTERNAL_UID_PREFIX` 匹配 `^[A-Za-z0-9_-]{1,40}$` | 503 |
| `KYC_REDIRECT_URL` 是 HTTPS、≤200、无凭据 | 503 |
| `KYC_NOTIFY_URL` 同上 | 503 |
| 有手机号，或邮箱合法且 ≤64 | 409 |
| 签名器已绑定 | 503 |

### 3.2 锁内流程

```mermaid
sequenceDiagram
    participant KYC as MemberKycService
    participant Link as YabandRemitMemberRepository
    participant Client as YabandRemitClient
    participant Up as 雅本 API
    participant DB as 数据库

    KYC->>KYC: closures->approved(member)
    alt 已通过注销
        KYC-->>KYC: 409 账号正在注销
    end
    KYC->>Link: getOrCreate(member)
    Link->>DB: firstOrCreate yaband_remit_members
    alt uid 为空
        KYC->>Link: rememberExternalUid(prefix-memberId)
        Link->>DB: UPDATE external_uid
        KYC->>Client: createMember(create_request_id, notify, {external_uid, contact})
        Client->>Up: POST /api/kyc/new
        Up-->>Client: user.uid
        Client->>Client: 校验 uid 与 external_uid
        KYC->>Link: saveState(link, uid, null)
    end
    KYC->>Client: queryKyc(uuid, uid)
    Up-->>Client: 状态
    KYC->>Link: saveState(link, uid, status)
    alt can_start_idv 为 false
        KYC-->>KYC: 409 当前状态无法发起身份验证
    end
    KYC->>Client: startIdv(uuid, uid, redirect, notify)
    Client->>Up: POST /api/kyc/idv
    Up-->>Client: url
    Client->>Client: 校验 HTTPS
    KYC-->>KYC: {url}
```

### 3.3 数据写入

| 时机 | 表 | 字段 |
| --- | --- | --- |
| 首次进入 | `yaband_remit_members` | insert `member_id`、`create_request_id` |
| 开户前 | `yaband_remit_members` | `external_uid = {prefix}-{memberId}` |
| 开户成功 | `yaband_remit_members` | `uid` |
| 每次查询 | `yaband_remit_members` | `statuses`（覆盖） |
| 状态变化 | `member_notifications` | 新增消息 |

## 4. 提交资料（`POST /app/kyc/profile`）

```mermaid
sequenceDiagram
    participant App
    participant KYC as MemberKycService
    participant Client as YabandRemitClient
    participant Up as 雅本 API

    App->>KYC: 资料字段
    KYC->>KYC: closures->approved
    KYC->>KYC: link.uid 必须存在
    KYC->>Client: queryKyc
    alt can_submit_profile 为 false
        KYC-->>App: 409 当前状态无法提交认证资料
    end
    KYC->>Client: submitProfile(uuid, uid, notify, profile)
    Client->>Up: POST /api/kyc/profile
    Up-->>Client: 新状态
    Client->>Client: 校验响应 uid
    KYC->>KYC: syncState
    KYC-->>App: 最新状态
```

资料字段：

| 字段 | 校验 |
| --- | --- |
| `first_name` / `last_name` | ≤64 |
| `nationality` | `^[A-Z]{2}$` |
| `id_type` | `national_id` / `passport` / `residence_permit` |
| `id_number` | ≤64 |
| `expiry_date` | `Y-m-d`，≥ 今天 |
| `birthday` | `Y-m-d`，< 今天 |
| `gender` | `M` / `F` |
| `address.country` | `^[A-Z]{2}$` |
| `address.address_line1` / `post_code` / `city` | ≤64，必填 |
| `address.address_line2` | ≤64，可选（`null` 时移除该键） |

## 5. 状态同步（`syncState()`）

```
before = link.statuses ?? []
新状态 = YabandKycStatus::fromQuery(上游响应)

notice =
  before.kyc_passed === false && 新.kyc_passed === true
      → 身份认证已通过
  不需要更新资料 && 新状态需要更新资料
      → 请更新身份认证资料
  其他
      → null

事务内：
  saveState(link, uid, 新状态)
  若有 notice：INSERT member_notifications (request_id = uuid, broadcast: false)

事务外：
  若有 notice：Broadcast users.{memberId} notifications.changed
```

「需要更新资料」：`kyc_status_code=5003 && remit_status_code=4002 && idv_status_code=2002`。

## 6. 上游回调（`kyc` 事件）

```mermaid
sequenceDiagram
    participant Up as 雅本
    participant Cb as YabandRemitCallbackController
    participant Verifier as CallbackVerifier
    participant KYC as MemberKycService
    participant Client as YabandRemitClient

    Up->>Cb: POST /callbacks/yaband/remit/kyc
    Cb->>Cb: 要求 JSON、≤256KB
    Cb->>Verifier: verifies(kyc, rawBody, payload)
    Verifier-->>Cb: true
    Cb->>Cb: 校验 mid 与 type
    Cb->>KYC: refreshNotified(uid)
    KYC->>KYC: findByUid → 会员锁
    KYC->>Client: queryKyc 主动查询
    Client-->>KYC: 最新状态
    KYC->>KYC: syncState
    KYC-->>Cb: success
    Cb-->>Up: 200 "ok"
```

关键点：**通知只用于定位会员，状态以主动查询为准**。

## 7. 认证状态对下单的影响

```
MemberCheckoutService::submit()
  → 若订单尚无 trade_id：kyc->status(member) 强制刷新
  → 要求 statuses.kyc_passed === true
  → 要求 statuses.remittance_enabled === true
```

即：**旧的认证通过快照不能放行下单**，必须实时查询。

## 8. 失败排查

| 现象 | 原因 |
| --- | --- |
| `/kyc/idv` 503 | 前缀、回跳地址或通知地址未配置 |
| `/kyc/idv` 409 请先查看认证进度 | `can_start_idv=false`（已提交或已通过） |
| `/kyc/profile` 409 | `can_submit_profile=false` |
| 502 用户编号不匹配 | 上游返回的 UID 与本地绑定不一致 |
| 回调 403 | 验签失败或 `mid` 不匹配 |
| 回调 404 | 本地无该 UID 的绑定 |
| 一直 `registered: false` | 未调用 `/kyc/idv`，绑定未创建 |
