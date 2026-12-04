# uni-app 客户端模板

目录：`app`

依赖安装与静态检查使用 Node.js 24 LTS：`npm ci`、`npm exec -- tsc --noEmit`。类型检查不替代 HBuilderX 的目标平台编译；依赖升级还须执行经授权的 `npm audit --audit-level=low` 或 OSV 离线审计。

2026-11-21 依赖修复后，App 的 npm 审计仍有 22 个依赖条目告警（15 high、2 moderate、5 low），不代表 22 个独立业务漏洞。用户于 2026-11-22 确认暂缓处理这些遗留告警，保留已验证的兼容依赖；打包不会消除告警，后续升级和交付须重新评估。本项目当前仅供指定人员私下测试，不公开上架苹果或谷歌商店，不开放公开测试或邀请链接。

这是一个轻量的 uni-app + Vue 3 + TypeScript 起步模板，保留登录、首页、个人中心、资料编辑、统一请求与会话管理。H5/App 使用短信验证码登录，小程序保留微信登录并可切换短信；新微信身份需验证手机号并明确确认关联。不提供 mock。商品、订单、支付、钱包、客服等具体业务不放入模板。

## 保留能力

- 登录与登录态缓存
- 当前用户信息与退出登录
- 首页和“我的”两个 tabBar 页面
- 个人资料编辑分包页
- 统一 HTTP 请求、401 处理和登录后跳转
- 公共导航栏、胶囊底栏、空态、操作面板、图文卡、个人信息和菜单组件
- 接口地址与错误工具

## 目录

```text
app/
  handlers/
  navigation/
components/
  navbar/
config/
modules/
  auth/
  home/
  profile/
request/
shared/
  session/
  types/
  utils/
subPackages/
  login/
  profile/
static/
App.vue
main.ts
pages.json
manifest.json
uni.scss
```

## 运行

App 和小程序仍用 HBuilderX 打开 `app` 目录运行，交付前至少完成一次目标平台运行和发行构建。

本地模拟后端使用独立 SQLite 和合成账号。客户端的模拟报价明确提示不会扣款，模拟认证直接刷新认证状态，原有真实认证仍使用雅本 HTTPS 页面。后端配置见 [渠道和接口安全](../backend/README.md#雅本汇款)。

Android/iOS 的设备签名模块由 HBuilderX 原生编译。Android 使用 AndroidKeyStore，iOS 使用 Secure Enclave，两端都按 P-256 签署高风险写入请求。`VITE_REMIT_DEVICE_SIGNING=true` 后登录时同步设备公钥，旧包及现有会话不具备签名能力。与后端的 `REMIT_REQUIRE_DEVICE_SIGNATURES` 开关协调，先用可签名的测试包验证登录、签名请求、退出与重新登录，再启用强制校验。

### 当前测试与保密要求（2026-11-21）

筷子闪汇当前只做 Android、iOS App；下文保留的 H5/小程序模板说明不代表新增交付目标。当前仅向指定测试人员私下分发，不公开上架 Apple App Store 或 Google Play，不开放公开测试、预注册或公开邀请链接。正式公开发布须由项目负责人另行确认。

iOS 可使用 TestFlight 指定邮箱邀请测试；Android 可使用签名 APK 定向交付，或 Google Play 内部测试的指定账号名单。采用商店测试渠道也须先获授权、准备账号及签名资料；本次没有上传或修改任何商店配置。参见 [Apple 测试邀请](https://developer.apple.com/help/app-store-connect/test-a-beta-version/invite-external-testers/) 和 [Google Play 内部测试](https://support.google.com/googleplay/android-developer/answer/9845334)。测试包和项目截图不公开传播。

雅本确认 sandbox 的 IDV 为真实身份及活体认证，付款会真实扣款，下发也是真实资金到账。测试域名不代表模拟资金环境。只读查询和本地验证可以继续；真实身份认证、付款、下发、退款须使用已确认的测试人员和本人账户，并单独确认具体测试操作。

### App 原生启动图

资产位于 `native-splash/`。Android 使用 480×762、720×1242、1080×1882 三档 `.9.png`，iOS 使用包含 `LaunchScreen.storyboard` 和两档 PNG 的 `LaunchScreen.zip`。`manifest.json` 使用项目内相对路径。iOS 等比例完整呈现启动图，四周由同色背景填充。Android 和 iOS 安装包从原生启动图直接进入业务入口，H5 直接进入业务入口。

使用 HBuilderX 的「App 启动界面配置」核对路径并打包安装，再分别冷启动验证。普通运行基座的启动图由基座决定。参见 [DCloud 启动界面配置](https://uniapp.dcloud.net.cn/tutorial/app-splashscreen.html)。

### 隐私提示、模块和 Google Play 打包

- Android 原生提示读取 `androidPrivacy.json`，打开本地 `static/privacy.html`。Android、iOS 和 H5 的登录及账户设置也可打开这份联调版政策。正式发布前，补齐运营主体、隐私联系方式、资料保留期限与第三方清单，并发布为可公开访问的隐私政策网址。使用自定义基座或签名包清除数据后，测试首次启动、查看政策、同意和拒绝。参见 [DCloud Android 原生隐私提示](https://uniapp.dcloud.net.cn/tutorial/app-privacy-android.html)。
- 一期启用 `Camera`（相机和相册），用于主动拍摄和选择补件图片。iOS 已配置摄像头和相册读取用途。相册写入、麦克风、定位和 Face ID 权限说明留空。PDF 走系统文档选择。短信由服务端发送，客服和站内消息走网络。雅本认证及付款通过 HTTPS 托管页面，HBuilderX 的实人认证、系统 Face ID、Messaging、OAuth 和 Payment 模块按现有接入方式留空。参见 [DCloud App 模块配置](https://uniapp.dcloud.net.cn/tutorial/app-modules.html)。
- 推送走 UniPush 2.0。实际项目开通并配置 Google FCM 和 Apple APNs 后，再在 HBuilderX 开启相应推送模块，按本文的「App 系统推送」配置并真机验证。原生通知授权在验证正式编译包时单独检查。
- Android 目标 API 设置为 `36`，最低 API 设置为 `26`，CPU 架构包含 `armeabi-v7a` 和 `arm64-v8a`。Android 和 iOS 的打包图标位于 `native-icons/`。URL Schemes 和 iOS Associated Domains 在接到正式回跳规范后配置。Android 启动时的存储和电话状态授权请求已关闭。首次正式打包选「GooglePlay(AAB)」，检查实际 AAB 的目标 API、64 位原生库的 16 KB 页对齐和最终合并的权限。安装包权限由引擎和 SDK 一并产生。参见 [Google Play 目标 API 要求](https://support.google.com/googleplay/android-developer/answer/11926878) 和 [Android 16 KB 页面支持](https://developer.android.com/guide/practices/page-sizes)。
- Google Play 要求偶尔选图使用系统选择器。现有 uni-app App 选图走 `uni.chooseImage`。正式 AAB 如声明 `READ_MEDIA_IMAGES` 或 `READ_MEDIA_VIDEO`，需先验证系统选择器方案及补件上传，再移除广泛访问权限。参见 [Google Play 照片和视频权限](https://support.google.com/googleplay/android-developer/answer/14115180)。
- 使用经验证的组织开发者账号提交汇款 App。Play Console 填写正式隐私政策链接、Data safety、审核人员登录方式、广告声明、目标受众、内容分级及金融功能声明（汇款类别为 Money transfer and wire services）。会员可在 App 内注册时，同时提供公开的站外注销申请入口，并核实后台最终执行和依法保留数据的处理流程。参见 [开发者账号要求](https://support.google.com/googleplay/android-developer/answer/10788890)、[送审配置](https://support.google.com/googleplay/android-developer/answer/9859455)、[账号删除要求](https://support.google.com/googleplay/android-developer/answer/13327111) 和 [金融功能声明](https://support.google.com/googleplay/android-developer/answer/13849271)。

H5 也可以在命令行运行（uni-app Vue3 CLI，Node 24+）：

```bash
npm install
npm run dev:h5    # http://localhost:5173
npm run build:h5  # 产物在 unpackage/dist/build/h5
```

项目沿用 HBuilderX 目录结构（`manifest.json`、`pages.json` 在根目录），`scripts/h5.mjs` 会在 CLI 启动前把 `UNI_INPUT_DIR` 指向根目录。

App 默认接口根地址为 `https://api.kzremit.com/`，例如协议读取为 `https://api.kzremit.com/app/agreements/terms`。需要覆盖时，复制 `.env.example` 为 `.env.local` 并设置 `VITE_APP_BASE_URL`；本地后端调试可显式填 `http://127.0.0.1:8688/`，真机运行应使用可访问的 HTTPS 地址。旧 `/api/` 地址由服务端保留兼容。重建或重新打包后配置才进入安装包，已安装的旧包不会自动切换地址。后台管理员仅用于管理端，不能作为 App 会员登录，当前测试服务器正式短信未接入。

模板没有 mock。默认接口与 `api/spring-boot` 的 App 端点配套：短信/微信登录、微信手机关联、退出、当前会员、资料修改和文件上传，成功业务码为 `0`。需配置实际短信与微信服务，不能使用固定验证码；身份冲突不自动合并。更换后端时需同步调整 Repository 与 `request/http.ts` 的响应解包。

首次使用时需要替换：

- `manifest.json` 中的应用名、DCloud App ID、微信 App ID、H5 标题与实际权限
- 接口环境变量或 `config/api.ts` 中的本地兜底地址
- `pages.json` 中的页面标题和 tab 文案
- `static/` 中的 Logo、tab 图标和协议图标，以及 `uni.scss` 中的主题变量
- 登录页中的品牌、登录说明、用户协议和隐私条款入口
- `package.json` 的项目名与 `shared/session/storage.ts` 的存储 key
- 登录方式及对应服务端接口

真实 App ID、生产域名、Secret、用户数据和项目品牌不得提交回模板仓库。

## 开发约定

- 主包业务放在 `modules/`；非首屏页面放在 `subPackages/`，分包只引用主包能力。
- 页面文件命名为 `*Page.vue`，页面 hook 命名为 `use*Page.ts`。
- 页面不直接请求接口或读写本地存储。
- 新页面同步注册到 `pages.json`。
- 主题变量放在 `uni.scss`。
- 详细规则见 `docs/architecture/app.md`。

## 组件恢复说明

网校通用组件、原始图片和交互已按需恢复；首页“组件示例”可直接操作。复用入口、字号/内外边距与验证边界见 [组件基准](../docs/ui/visual-baseline.md)。

## Android 测试包短信联调

在本机私有打包配置设置 `VITE_REMIT_APK_SMS_AUTOFILL=true`，将 `VITE_APP_BASE_URL` 指向本机隔离测试 API。USB 真机测试可在 ADB 使用 `adb reverse tcp:8696 tcp:8696`，并将 API 地址设为 `http://127.0.0.1:8696/`。

Laravel 独立测试进程使用 `APP_ENV=local`、独立 SQLite、`REMIT_CHANNEL=local`、`REMIT_SMS_CHANNEL=twilio`、`REMIT_REAL_SMS_LOGIN_ENABLED=true`、`REMIT_SMS_TEST_AUTOFILL=true`，在私有环境中设置 `REMIT_APK_SMS_AUTOFILL_MOBILE` 为唯一的已授权 `+86` 测试号码。该号码进入专用模拟会话。其他号码使用 Twilio 真正收码。离线推送送达仍使用符合现有设备绑定规则的会话验证。

需要让普通新测试账号也能自行选择订单状态时，在该独立进程设置 `REMIT_LOCAL_FULL_APP_TESTING=true` 并配置 `REMIT_LOCAL_RATE_TEN_THOUSANDTHS`。账号登录后可完成模拟认证、收款账户选择、报价、下单、补件、退款和模拟注销。测试券可在首页领取，也可用 `TESTREMITWELCOME2026` 兑换另一张券。报价优先使用该测试库保存的规则，库内没有规则时使用模拟费率和预计到账时间。订单详情中的「选择模拟状态」只操作当前会员自己的模拟订单。

## 系统推送（Google FCM 与 Apple APNs）

1. 在 DCloud 开发者中心用实际 App ID 开通 UniPush 2.0，绑定与 HBuilderX 一致的 uniCloud 服务空间。本仓库提供阿里云服务空间目录的转发函数；项目使用其他服务商时将函数放入对应空间的 cloudfunctions 目录。
2. Android 只勾选 Google FCM 离线 SDK。准备实际 Android 包名、签名 SHA-1、匹配该包名的 google-services.json 和 Firebase Cloud Messaging HTTP v1 服务账号配置。iOS 使用 Apple APNs，准备 Bundle ID、Push Notifications 能力、推送密钥或证书，以及同一 Bundle ID 的打包签名和描述文件。
3. 关联服务空间后，由运维上传 remit-member-push 云函数、启用 HTTPS URL 访问，并在云函数环境变量设置 REMIT_PUSH_APP_ID 和 REMIT_PUSH_BRIDGE_SECRET。服务空间按 DCloud 文档准备 opendb-tempdata、opendb-device、uni-id-device。服务端和云函数使用相同的随机转发密钥，密钥仅放在各自的服务端环境。
4. Laravel 设置 REMIT_PUSH_ENABLED=true、REMIT_PUSH_BRIDGE_URL 和 REMIT_PUSH_BRIDGE_SECRET。执行数据库迁移，使用现有异步队列连接运行 php artisan queue:work --queue=member-push --timeout=15。App 设置 VITE_REMIT_PUSH_ENABLED=true，在 HBuilderX 为 manifest.json 中的 App ID 勾选 UniPush 2.0 离线推送并构建自定义调试基座。推送默认关闭。
5. 使用支持 Google 移动服务的 Android 和已允许系统通知的 iPhone，分别验证前台、后台、关闭 App 隔夜后收到汇款通知、登录后查看消息、换号和退出隔离。测试包需能访问测试 Laravel HTTPS API。登录令牌有效期为两小时，系统汇款进度提醒可发往最近 14 天内绑定的设备。退出或注销账号后相应设备绑定随令牌撤销删除。

参考 [UniPush 2.0 开通](https://uniapp.dcloud.net.cn/uni-push/open.html)、[FCM 配置](https://uniapp.dcloud.net.cn/unipush_vendor_config.html#fcm) 和 [APNs 配置](https://docs.getui.com/getui/mobile/ios/apns/)。

## 筷子闪汇界面预览

在 HBuilderX 中打开 `app` 目录，运行到浏览器即可进入汇款预览。输入 9 位演示手机号并勾选协议，使用演示验证码 `805426` 登录。付款页可预览 SEPA、Apple Pay 和银行卡的费用，普通订单提交补件后可分别预览审核通过及退款。验证、支付、补件、客服和订单状态均使用本地演示数据。PHP 接入时通过 `VITE_APP_BASE_URL` 配置业务 API，正式报价、认证和订单状态由后端返回。
