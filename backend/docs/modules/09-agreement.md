# 协议管理

## 1. 职责

- 对外提供最新发布的「服务条款」与「隐私政策」纯文本。
- 后台支持独立草稿编辑与发布，草稿不对 App 公开。
- 用修订号防止多人同时编辑互相覆盖。

## 2. 涉及类

| 类 | 职责 |
| --- | --- |
| `Service/Remittance/AgreementService` | 读取、草稿保存、发布 |
| `Repository/Remittance/AgreementRepository` | 发布版本（只追加） |
| `Repository/Remittance/AgreementDraftRepository` | 草稿（按 kind 唯一） |
| `Controller/Common/AgreementController` | 公开读取 + 后台编辑 |

## 3. 两种内容

| 表 | 语义 | 是否公开 |
| --- | --- | --- |
| `remit_agreement_versions` | 已发布版本，只追加 | 是（最新一条） |
| `remit_agreement_drafts` | 单条草稿，按 `kind` 唯一 | 否 |

`kind` ∈ `terms`、`privacy`。

## 4. 公开读取

`GET /app/agreements/{kind}`：

```php
latest($kind) → 最新发布版本
```

响应：

```json
{ "document": { "version": "3", "body": "...", "published_at": "2026-11-17T09:00:00+00:00" } }
```

未发布过时 `document = null`（仍是成功响应）。

只返回 `version`、`body`、`published_at`，不暴露发布人。

## 5. 后台编辑

`GET /admin/remittance/agreements/{kind}`：

```json
{
  "document": { "version": "3", "body": "...", "published_at": "..." },
  "draft": { "body": "...", "revision": "uuid", "updated_at": "..." }
}
```

响应头带 `Cache-Control: private, no-store`。

## 6. 保存草稿（`saveDraft()`）

```
1. 事务（attempts: 3）
2. checkedDraft(kind, revision)：
   · drafts->lock(kind)                        // 行锁
   · 草稿存在且 revision 不匹配 → abort(409)
   · 草稿不存在但传了 revision → abort(409)
3. 草稿存在 → update(body, revision: 新 UUID, updated_by)
   草稿不存在 → create(kind, body, revision: 新 UUID, updated_by)
4. 返回 {body, revision, updated_at}
```

并发首次插入由 `kind` 唯一约束兜底，捕获 `UniqueConstraintViolationException` 后 `abort(409, '草稿已更新，请重新加载后再操作')`。

请求体：`{body: string ≤30000, draft_revision: uuid|null}`。

**`draft_revision` 必须出现该键**（`present`），允许为 `null`（表示「我看到的是一份不存在的草稿」）。

## 7. 发布（`publish()`）

```
1. 事务（attempts: 3）
2. 若请求带 draft_revision：
   a. checkedDraft(kind, revision)             // 校验草稿未被他人修改
   b. 发布后删除该草稿
3. agreements->publish(kind, body, staffId)    // 追加新版本
4. 返回 {version, body, published_at}
```

请求体：`{body: string ≤30000, draft_revision?: uuid|null}`。

差异：

| 场景 | 草稿处理 |
| --- | --- |
| 带 `draft_revision`（含 `null`） | 校验后删除草稿 |
| 不带 `draft_revision` | 不校验、不删除草稿（旧客户端行为） |

设计意图：旧版客户端发布时不会误删他人刚保存的草稿。

## 8. 修订号语义

`revision` 是每次保存生成的新 UUID，代表「草稿的某一版」。

| 客户端持有 | 服务端状态 | 结果 |
| --- | --- | --- |
| `null` | 无草稿 | 允许创建 |
| `null` | 有草稿 | 409（他人已创建） |
| UUID-A | 草稿 revision = UUID-A | 允许更新 |
| UUID-A | 草稿 revision = UUID-B | 409（已被他人更新） |
| UUID-A | 无草稿 | 409（草稿已被发布或删除） |

## 9. 关键规则

1. **发布只追加**：`remit_agreement_versions` 永不更新或删除。
2. **草稿单例**：每个 `kind` 最多一份草稿。
3. **草稿不公开**：`GET /app/agreements/{kind}` 只读发布版本。
4. **纯文本**：正文为纯文本，不做 HTML 渲染或过滤。
5. **长度上限 30000**：Controller 与数据库字段（mediumText）都有限制。
6. **发布人不外泄**：公开响应不含 `published_by`。

## 10. 错误码

| 场景 | code | HTTP |
| --- | --- | --- |
| 草稿已更新，请重新加载 | 409 | 409 |
| 正文超长 / 缺失 | 400 | 400 |
| 无 `remit:rules:manage` 权限 | 403 | 403 |
