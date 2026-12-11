<template>
  <view
    class="remit remit-session"
    :class="{ 'remit-home': onHome, 'remit-figma-surface': usesFigmaSurface, 'remit-reference-surface': usesReferenceSurface,
      'session-has-header': !onHome, 'session-figma-header': usesFigmaSurface && !visibleOrderView?.hasWhiteHeader }"
    data-mode="local-session"
    :data-screen="chatVisible ? 36 : undefined"
  >
    <view v-if="!onHome" class="top session-top">
      <button
        v-if="showBack && !visibleOrderView?.showingSentResult" class="back-hit" role="button" tabindex="0" aria-label="返回"
        :disabled="(Boolean(confirmation) || settingsOpen) && busy" @tap="back"
      >
        <view v-if="usesReferenceSurface || chatVisible" class="reference-back">
          <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
        </view>
        <image v-else class="round-icon" src="/static/remit/back.svg" mode="aspectFit" />
      </button>
      <view v-if="chatVisible" class="chat-navigation-title">
        <text>{{ pageTitle }}</text>
        <text class="chat-navigation-status" :class="{ 'is-live': live && !status }">
          {{ live && !status ? '实时更新' : '可留言' }}
        </text>
      </view>
      <text v-else>{{ pageTitle }}</text>
      <button
        v-if="profileOpen && !subPageOpen"
        class="icon-control profile-settings"
        aria-label="设置"
        @tap="settingsOpen = true"
      >
        <image src="/static/remit/settings.svg" mode="aspectFit" aria-hidden="true" />
      </button>
      <button v-if="visibleOrderView?.showingSentResult" class="top-action" @tap="back">完成</button>
      <button v-if="chatVisible" class="top-action" @tap="chatOrdersOpen = true">订单</button>
      <button v-if="inboxVisible" class="top-action"
        :disabled="!inbox?.canMarkAll" @tap="inbox?.markAll()">全部已读</button>
    </view>

    <RemitInbox
      v-if="inboxOpen" v-show="inboxVisible" ref="inbox"
      :page-visible="props.pageVisible && inboxVisible" :target-notice="targetNotice" @expired="expire"
      @unread="inboxCount = $event" @ticket="openTicket" @order="openNoticeOrder" @material="openNoticeMaterial" />
    <RemitHelp v-if="helpOpen" v-show="!chatOpen" class="session-content" @contact="chatOpen = true" />
    <RemitSupportConversation v-if="chatOpen" v-show="chatVisible" :messages="messages" :sending="sending" :status="status"
      :order-reference="supportOrder" :send="send" :refresh="() => refresh()" />
    <RemitOrders
      v-if="chatOrdersOpen" ref="chatOrderView" :initial-order="supportOrder" :detail-only="Boolean(supportOrder)"
      read-only :page-visible="props.pageVisible" @expired="expire"
    />
    <RemitMaterials
      v-if="materialTarget" :key="materialTarget" ref="materialsView" :target-reference="materialTarget" :start-in-editor="!orderDetail"
      @expired="expire" @leave="closeMaterials"
    />

    <view v-if="!member && props.allowLocalLogin" class="body auth session-content">
      <text class="heading">测试账号登录</text>
      <text class="description">仅用于本地联调。</text>
      <view class="phone card"><input v-model="email" placeholder="请输入测试邮箱" aria-label="测试邮箱" /></view>
      <view class="phone card"><input v-model="password" password placeholder="请输入密码" aria-label="密码" /></view>
    </view>

    <view v-else-if="paymentEditor" class="payout-selection payment-editor session-content">
      <view class="payout-selection-content">
        <view class="payout-selection-options" role="group" aria-label="付款方式">
          <button
            v-for="method in paymentComparison" :key="method.value" class="card payout-selection-option"
            :class="{ 'is-selected': paymentEditor === method.value }" :aria-pressed="paymentEditor === method.value"
            :disabled="busy || (method.value === 'applePay' && !applePayAvailable)"
            @tap="paymentEditor = method.value"
          >
            <view class="payout-selection-icon" aria-hidden="true">
              <image v-if="method.value === 'card'" src="/static/remit/bank-card.svg" mode="aspectFit" />
              <text v-else>{{ method.icon }}</text>
            </view>
            <view class="payout-selection-label">
              <text class="block">{{ method.label }}</text>
              <text v-if="method.value === 'applePay' && !applePayAvailable" class="selection-detail">请在钱包中添加可用的银行卡</text>
              <view v-else-if="method.charges" class="selection-detail payment-charges">
                <text>通道费 €{{ formatAmount(method.charges.channel_fee_minor) }}</text>
                <text>{{ method.estimated ? '预计合计' : '合计' }} €{{ formatAmount(method.charges.total_payable_minor) }}</text>
              </view>
              <text v-else class="selection-detail">报价后显示费用</text>
            </view>
            <view class="payout-selection-mark" aria-hidden="true" />
          </button>
        </view>
        <text class="selection-caution payment-caution">{{ paymentCaution }}</text>
      </view>
      <view class="footer">
        <text v-if="error" class="hint offer" role="alert">{{ error }}</text>
        <button class="primary" :disabled="busy" @tap="savePaymentMethod">
          {{ quote && paymentEditor !== paymentMethod ? '确认并重新报价' : '使用此付款方式' }}
        </button>
      </view>
    </view>
    <view v-else-if="declarationEditor" class="payout-selection declaration-editor session-content">
      <view class="payout-selection-content">
        <text class="selection-caution declaration-caution">请按本笔汇款实际情况填写。</text>
        <text class="heading declaration-title">请补充本笔用途</text>
        <view class="declaration-purposes" role="group" aria-label="汇款用途">
          <button v-for="purpose in transferPurposes" :key="purpose.value" class="purpose-option"
            :class="{ 'is-selected': declarationEditor.form.purpose === purpose.value }"
            :aria-pressed="declarationEditor.form.purpose === purpose.value" @tap="setDeclarationChoice('purpose', purpose.value)"
          >{{ purpose.label }}</button>
        </view>
        <textarea v-if="declarationEditor.form.purpose === '05'" v-model="declarationEditor.form.explanation"
          class="card declaration-explanation" maxlength="200"
          placeholder="请说明具体用途（最多200字）" aria-label="具体汇款用途" @input="error = ''"
        />
        <text class="declaration-source-title">资金来源</text>
        <view class="payout-selection-options declaration-sources" role="group" aria-label="资金来源">
          <button v-for="source in fundSources" :key="source.value" class="card payout-selection-option"
            :class="{ 'is-selected': declarationEditor.form.source_of_funds === source.value }"
            :aria-pressed="declarationEditor.form.source_of_funds === source.value"
            @tap="setDeclarationChoice('source_of_funds', source.value)"
          >
            <view class="payout-selection-icon" aria-hidden="true">{{ source.label[0] }}</view>
            <view class="payout-selection-label">
              <text class="block">{{ source.label }}</text>
              <text class="selection-detail">{{ source.description }}</text>
            </view>
            <view class="payout-selection-mark" aria-hidden="true" />
          </button>
        </view>
      </view>
      <view class="footer">
        <text v-if="error" class="hint offer" role="alert">{{ error }}</text>
        <button class="primary" @tap="saveDeclaration">{{ declarationEditor.quote ? '保存并继续' : '保存汇款信息' }}</button>
      </view>
    </view>
    <RemitPayoutAccounts v-else-if="payoutAccountsOpen" ref="payoutAccountsView" :page-visible="props.pageVisible"
      :simulated="member?.simulation_mode" :preferred-method="payoutSelection?.quote.payout_method ?? payoutMethod"
      :selectable="Boolean(payoutSelection)"
      :selected-reference="payoutSelection?.bank ? payoutSelection.bank.selected : payoutSelection?.selected"
      @expired="expire" @select="pickManagedRecipient" />
    <view v-else-if="payoutSelection" class="payout-selection payout-account-picker session-content">
      <view class="payout-selection-content">
        <text class="payout-selection-note">{{ payoutSelection.bank && wechatPayoutSelection ? '收款人需先在微信「微汇款」小程序开通收款；未开通时会一直显示下发中，超过 2 天未开通将原路退款。' : payoutSelection.bank ? '建单成功后自动保存收款资料，每笔建单时都会核验。' : member?.simulation_mode ? '测试模式 · 不会扣款' : '仅支持实名认证用户本人的到账账户，付款前将核验账户信息。' }}</text>
        <view class="line">
          <text class="payout-section-title">{{ payoutSelection.bank || member?.simulation_mode ? '选择收款人' : (payoutMethod === 'wechat' ? '我的微信收款账户' : '我的银行卡') }}</text>
          <button v-if="member?.simulation_mode" class="text-button recipient-manage" :disabled="busy" @tap="payoutAccountsOpen = true">管理收款人</button>
        </view>
        <template v-if="payoutSelection.bank">
          <view v-if="payoutSelection.bank.cards.list.length" class="payout-selection-options" role="group" aria-label="常用收款人">
            <text class="payout-section-title">常用收款人</text>
            <button v-for="card in payoutSelection.bank.cards.list" :key="card.reference" class="card payout-selection-option"
              :class="{ 'is-selected': payoutSelection.bank.selected === card.reference }"
              :aria-pressed="payoutSelection.bank.selected === card.reference" :disabled="busy"
              @tap="selectSavedBankCard(card.reference)">
              <view class="payout-selection-label">
                <text class="block">{{ card.last_name }} {{ card.first_name }} · {{ card.masked_account }}</text>
                <text class="selection-detail">{{ bankRecipientRelationships[card.relationship] }}</text>
              </view>
              <view class="payout-selection-mark" aria-hidden="true" />
            </button>
            <view v-if="payoutSelection.bank.cards.total_pages > 1" class="bank-card-pages">
              <button class="text-button" :disabled="busy || payoutSelection.bank.cards.page <= 1"
                @tap="changeSavedBankPage(-1)">上一页</button>
              <button class="text-button" :disabled="busy || payoutSelection.bank.cards.page >= payoutSelection.bank.cards.total_pages"
                @tap="changeSavedBankPage(1)">下一页</button>
            </view>
            <button v-if="payoutSelection.bank.selected" class="text-button" :disabled="busy"
              @tap="selectSavedBankCard('')">填写新收款人</button>
          </view>
          <template v-if="!payoutSelection.bank.selected">
            <text class="payout-section-title">收款人关系</text>
            <view class="bank-relationship" role="group" aria-label="收款人关系">
              <button v-for="relationship in bankRelationships" :key="relationship" class="card bank-relationship-option"
                :class="{ 'is-selected': payoutSelection.bank.relationship === relationship }"
                :aria-pressed="payoutSelection.bank.relationship === relationship" :disabled="busy"
                @tap="selectBankRelationship(relationship)">{{ bankRecipientRelationships[relationship] }}</button>
            </view>
            <view v-if="wechatPayoutSelection" class="card bank-recipient-fields">
              <text>收款人姓（与微信实名一致）</text>
              <input v-model="payoutSelection.bank.form.last_name" maxlength="64" placeholder="如：王" aria-label="收款人姓" :disabled="busy" @input="error = ''" />
              <text>收款人名（与微信实名一致）</text>
              <input v-model="payoutSelection.bank.form.first_name" maxlength="64" placeholder="如：小明" aria-label="收款人名" :disabled="busy" @input="error = ''" />
              <text>收款人微信绑定手机号</text>
              <input v-model="payoutSelection.bank.form.phone" type="number" maxlength="11" placeholder="请输入 +86 手机号" aria-label="收款人微信绑定手机号" :disabled="busy" @input="error = ''" />
              <button class="text-button" :disabled="busy" @tap="showWechatPayoutGuide">如何开通微信收款？</button>
            </view>
            <view v-else class="card bank-recipient-fields">
              <text>持卡人姓</text>
              <input v-model="payoutSelection.bank.form.last_name" maxlength="64" placeholder="请输入姓" aria-label="持卡人姓" :disabled="busy" @input="error = ''" />
              <text>持卡人名</text>
              <input v-model="payoutSelection.bank.form.first_name" maxlength="64" placeholder="请输入名" aria-label="持卡人名" :disabled="busy" @input="error = ''" />
              <text>银联卡号</text>
              <input v-model="payoutSelection.bank.form.account" type="number" maxlength="25" placeholder="请输入卡号" aria-label="银联卡号" :disabled="busy" @input="error = ''" />
              <text>收款人手机号</text>
              <input v-model="payoutSelection.bank.form.phone" type="number" maxlength="11" placeholder="请输入 +86 手机号" aria-label="收款人手机号" :disabled="busy" @input="error = ''" />
            </view>
          </template>
        </template>
        <view v-else-if="payoutSelection.accounts.length" class="payout-selection-options" role="group" aria-label="到账账户">
          <button
            v-for="account in payoutSelection.accounts"
            :key="account.reference"
            class="card payout-selection-option"
            :class="{ 'is-selected': payoutSelection.selected === account.reference }"
            :aria-pressed="payoutSelection.selected === account.reference"
            @tap="payoutSelection.selected = account.reference"
          >
            <view class="payout-selection-icon" aria-hidden="true">
              <text v-if="payoutMethod === 'wechat'">微</text>
              <image v-else src="/static/remit/bank-card.svg" mode="aspectFit" />
            </view>
            <view class="payout-selection-label">
              <text class="block">{{ account.label }}</text>
              <text class="selection-detail" :class="{ 'payout-verified': payoutSelection.selected === account.reference }">
                {{ account.revision ? '模拟收款人' : account.relationship === '01' ? '模拟本人账户' : '本人已核验账户' }}
              </text>
            </view>
            <view class="payout-selection-mark" aria-hidden="true" />
          </button>
        </view>
        <RemitEmptyState v-else title="当前没有已核验的本人到账账户" image="/static/remit/bank-card.svg" />
        <text v-if="!payoutSelection.bank" class="payout-section-title">其他到账方式</text>
        <view v-if="!payoutSelection.bank" class="card payout-selection-option payout-unavailable">
          <text class="payout-selection-icon" aria-hidden="true">支</text>
          <view class="payout-selection-label"><text class="block">支付宝</text><text class="selection-detail">待开放服务</text></view>
          <text class="pill">即将开放</text>
        </view>
      </view>
      <view class="footer">
        <text v-if="error" class="hint offer" role="alert">{{ error }}</text>
        <button class="primary" :disabled="busy || (!payoutSelection.bank && !payoutSelection.selected)"
          @tap="confirmSelectedPayout">使用此到账方式</button>
      </view>
    </view>
    <RemitOrderConfirmation
      v-else-if="confirmation"
      class="session-content"
      :quote="confirmation.quote"
      :account-label="confirmation.accountLabel"
      :simulated-recipient="Boolean(confirmation.account?.revision)"
      :declaration="confirmation.declaration"
      :busy="busy"
      :error="error"
      :page-visible="props.pageVisible"
      @confirm="submitOrder"
      @account="confirmOrder(confirmation.quote)"
      @payment="openPaymentEditor"
    />
    <RemitCoupons v-else-if="couponsOpen" :page-visible="props.pageVisible"
      @select="selectCoupon" @expired="expire" />
    <RemitOrders
      v-else-if="ordersOpen" v-show="!chatOpen && !materialTarget" ref="orderView" :key="paymentReturnAttempt"
      :initial-order="returnOrder" :detail-only="inboxOpen"
      :page-visible="props.pageVisible && !chatOpen && !materialTarget"
      @expired="expire" @detail="orderDetail = $event" @support="supportForOrder"
      @remit="startAnotherRemit" @material="openNoticeMaterial"
    />
    <RemitTickets v-else-if="noticeTicket" :key="noticeTicket"
      :ticket-id="noticeTicket" :page-visible="props.pageVisible" @expired="expire" />
    <RemitKyc v-else-if="kycOpen" v-show="!chatOpen" ref="kycView" class="session-content" :page-visible="props.pageVisible && !chatOpen"
      @expired="expire" @home="leaveKycForHome" @support="chatOpen = true" />
    <view v-else-if="settingsDetail === 'fraud'" v-show="!chatOpen" class="body account-content settings-content session-content">
      <view class="card account-link">
        <view class="account-link-text">
          <text>核对收款人</text>
          <text class="account-link-description">汇款前核对收款人姓名和账号。对方临时要求更换账号时，请通过你已知的联系方式向本人确认。</text>
        </view>
      </view>
      <view class="card account-link">
        <view class="account-link-text">
          <text>保护验证码和密码</text>
          <text class="account-link-description">验证码和支付密码只在你主动发起的登录或付款页面输入，请勿告知任何人。</text>
        </view>
      </view>
      <view class="card account-link">
        <view class="account-link-text">
          <text>发现异常时暂停付款</text>
          <text class="account-link-description">遇到冒充客服、催促付款或要求共享屏幕，请立即停止操作并联系筷子闪汇客服。</text>
        </view>
      </view>
      <view class="settings-actions">
        <button class="primary" @tap="chatOpen = true">联系客服</button>
      </view>
    </view>
    <view v-else-if="settingsDetail === 'data'" class="body account-content settings-content session-content">
      <view class="card account-link">
        <view class="account-link-text">
          <text>下载范围</text>
          <text class="account-link-description">JSON 文件包含你的账户姓名、脱敏手机号、注册时间和汇款订单记录。请妥善保管下载的文件。</text>
        </view>
      </view>
      <view class="settings-actions">
        <text v-if="error" class="hint offer" role="alert">{{ error }}</text>
        <text v-else-if="accountDataDownloaded" class="account-link-description" role="status">个人数据文件已下载</text>
        <!-- #ifdef APP-PLUS -->
        <button v-if="accountDataPath" class="secondary" @tap="openAccountData">打开文件</button>
        <!-- #endif -->
        <button class="primary" :disabled="busy" @tap="downloadAccountData">{{ busy ? '下载中…' : '下载个人数据' }}</button>
      </view>
    </view>
    <view v-else-if="settingsOpen" class="body account-content settings-content session-content">
      <text class="account-section-title">账户与安全</text>
      <view v-if="member?.masked_phone !== undefined" class="card account-link">
        <view class="account-link-text">
          <text>手机号码</text>
          <text class="account-link-description">{{ member.masked_phone ?? '未绑定' }}</text>
        </view>
      </view>
      <button class="card account-link" @tap="settingsDetail = 'fraud'">
        <image class="account-icon" src="/static/remit/shield.svg" mode="aspectFit" />
        <view class="account-link-text"><text>反诈安全中心</text></view>
        <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
      </button>
      <!-- #ifdef APP-PLUS || H5 -->
      <button class="card account-link" @tap="settingsDetail = 'data'">
        <view class="account-link-text"><text>个人数据下载</text></view>
        <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
      </button>
      <!-- #endif -->
      <button class="card account-link" :disabled="busy" @tap="confirmClosure">
        <image class="account-icon" src="/static/remit/shield.svg" mode="aspectFit" />
        <view class="account-link-text">
          <text>{{ member?.simulation_mode ? '模拟注销' : '账号注销' }}</text>
        </view>
        <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
      </button>
      <!-- #ifdef APP-PLUS || H5 -->
      <text class="account-section-title legal-section-title">服务与法律</text>
      <button class="card account-link" @tap="emit('terms')">
        <view class="account-link-text">
          <text>汇款服务协议</text>
          <text class="account-link-description">账号使用和汇款服务条款</text>
        </view>
        <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
      </button>
      <button class="card account-link" @tap="emit('privacy')">
        <view class="account-link-text">
          <text>隐私政策</text>
          <text class="account-link-description">个人信息的收集、使用和保护</text>
        </view>
        <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
      </button>
      <!-- #endif -->
      <view class="settings-actions">
        <text v-if="error" class="hint offer" role="alert">{{ error }}</text>
        <button class="secondary account-logout" :disabled="busy" @tap="logout">退出登录</button>
        <text v-if="appVersion" class="settings-version">App 版本 {{ appVersion }}</text>
      </view>
    </view>
    <view v-else-if="profileOpen && member && !inboxOpen && !helpOpen" class="body account-content session-content">
      <view class="card account-identity">
        <text class="account-avatar">{{ member.userName.slice(0, 1) || '会' }}</text>
        <text class="account-name">{{ member.userName }}</text>
      </view>
      <view class="account-remittance-summary" role="group" aria-label="汇款统计">
        <view class="account-summary-column">
          <text class="account-summary-label">{{ accountSummary?.simulated ? '本月模拟汇款' : '本月已汇' }}</text>
          <text v-if="accountSummary" class="account-summary-value">€{{ formatAmount(accountSummary.monthly_sent_principal_minor) }}</text>
          <text v-else class="account-summary-status">{{ accountSummaryLoading ? '查询中' : '暂不可用' }}</text>
          <text class="account-summary-note">按本月下单且已下发统计</text>
        </view>
        <view v-if="accountSummary?.remaining_limit_minor != null" class="account-summary-column">
          <text class="account-summary-label">{{ accountSummary.simulated ? '模拟剩余额度' : '剩余额度' }}</text>
          <text class="account-summary-value">€{{ formatAmount(accountSummary.remaining_limit_minor) }}</text>
        </view>
      </view>
      <view class="account-links">
        <button v-for="link in accountLinks" :key="link.label" class="card account-link" @tap="link.open()">
          <image class="account-icon" :src="link.icon" mode="aspectFit" />
          <view class="account-link-text">
            <text>{{ link.label }}</text>
            <text class="account-link-description">{{ link.description }}</text>
          </view>
          <text v-if="link.badge" class="pill">{{ link.badge }}</text>
          <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
        </button>
      </view>
    </view>
    <view v-else-if="onHome" class="session-home-layout">
      <view class="line home-head session-home-head">
        <view class="brand">
          <view class="brand-tile"><image src="/static/remit/logo-home.svg" mode="aspectFit" /></view>
          <view><text class="brand-name">筷子闪汇</text><view class="brand-en" aria-label="KUAIZI REMIT"><text v-for="(letter, i) in brandEnLetters" :key="i" aria-hidden="true">{{ letter }}</text></view></view>
        </view>
        <button class="support icon-control home-support" role="button" aria-label="帮助与客服"
          hover-class="none" :disabled="busy" @tap="helpOpen = true">
          <image src="/static/remit/support.svg" mode="aspectFit" />
          <text v-if="unread" class="home-support-unread" :aria-label="`${unread} 条未读客服消息`" />
        </button>
      </view>
      <view class="home-content session-home session-content">
        <view v-if="announcement" class="promotion payment-notice">{{ announcement }}</view>
        <text v-if="member?.simulation_mode || quote?.simulated" class="description">测试模式 · 不会扣款</text>
        <view class="card quote-card">
          <view class="line quote-label"><text>汇款金额</text><text class="pill">EUR → CNY</text></view>
          <view class="currency">
            <view class="flag eu"><image src="/static/remit/eu.png" mode="scaleToFill" /></view><text>EUR</text>
            <input v-model="amount" type="digit" maxlength="12" class="currency-amount" aria-label="汇款金额" />
          </view>
          <view class="line quote-label"><text>收款金额</text><text class="muted">{{ quote?.eta ?? '' }}</text></view>
          <view class="currency">
            <image class="flag" src="/static/remit/china.svg" mode="aspectFit" /><text>CNY</text>
            <text class="currency-amount accent" :class="{ 'wide-amount': receiveAmountText.length >= 11, 'receive-pending': !quote }">
              {{ receiveAmountText }}
            </text>
          </view>
          <view class="line home-rate-line"><text>筷子闪汇优惠汇率</text><text>{{ quote ? (quote.rate_ten_thousandths / 10000).toFixed(4) : '—' }}</text></view>
          <view class="line payout home-payout-line">
            <view>
              <text>{{ payoutMethod === 'bank' ? '银行卡收款' : '微信收款' }}</text>
              <text class="muted block">人民币到账方式</text>
            </view>
            <button class="inline-action accent" role="button" tabindex="0" hover-class="none"
              :disabled="busy" @tap="openPayoutMethodChoice">更换</button>
          </view>
        </view>

        <view v-if="quote" class="quote-breakdown session-quote-costs" aria-label="报价费用">
          <view class="line">
            <text>汇款手续费</text>
            <view class="inline quote-fee-values">
              <text v-if="quote.discount_minor" class="strike">€{{ formatAmount(quote.base_fee_minor) }}</text>
              <text>€{{ formatAmount(quote.base_fee_minor - quote.discount_minor) }}</text>
            </view>
          </view>
          <view v-if="quote.channel_fee_minor" class="line"><text>付款通道费</text><text>€{{ formatAmount(quote.channel_fee_minor) }}</text></view>
          <button class="line quote-coupon-row" hover-class="none" :disabled="busy" @tap="couponsOpen = true">
            <text>优惠券</text>
            <view class="inline">
              <text :class="{ offer: selectedCoupon }">{{ selectedCoupon?.title ?? '选择优惠券' }}</text>
              <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
            </view>
          </button>
          <view v-if="quote.payment_notice" class="promotion payment-notice">{{ quote.payment_notice }}</view>
        </view>

        <text v-if="quote?.mode === 'local_estimate'" class="description">试算报价不锁定汇率。</text>
      </view>
    </view>

    <view v-if="!member && props.allowLocalLogin" class="footer">
      <text v-if="error" class="hint offer" role="alert">{{ error }}</text>
      <button class="primary" :disabled="busy" @tap="login">{{ busy ? '请稍候' : '登录' }}</button>
    </view>
    <view v-if="showTabs" class="session-bottom">
      <view v-if="onHome" class="footer quote-footer">
        <text v-if="error" class="hint offer quote-feedback" role="alert">{{ error }}</text>
        <view class="line quote-footer-action">
          <view v-if="quote" class="home-savings">
            <text class="muted block">合计支付</text>
            <text class="price">€{{ formatAmount(quote.total_payable_minor) }}</text>
          </view>
          <button class="primary" hover-class="none" :disabled="busy" @tap="continueQuote">{{ quoteActionLabel }}</button>
        </view>
      </view>
      <view class="tabs" aria-label="主导航">
        <button
          v-for="tab in sessionTabs" :key="tab.key" class="tab" :class="{ active: activeTab === tab.key }"
          hover-class="none"
          :aria-current="activeTab === tab.key ? 'page' : undefined" :disabled="busy || claimingOffer" @tap="selectTab(tab.key)"
        >
          <image :src="tab.icon" mode="aspectFit" /><text>{{ tab.label }}</text>
        </button>
      </view>
    </view>
    <RemitCouponOffer
      v-if="homeOffer && onCouponHome && !busy"
      :coupon="homeOffer"
      :busy="claimingOffer"
      :error="offerError"
      @claim="claimHomeOffer"
      @dismiss="dismissHomeOffer"
    />
    <ChoiceSheet
      v-if="onHome && payoutMethodChoiceOpen"
      title="人民币到账方式"
      :options="payoutMethods"
      :selected="payoutMethod"
      @select="selectPayoutMethod"
      @close="payoutMethodChoiceOpen = false"
    />
  </view>
</template>

<script setup lang="ts">
const brandEnLetters = Array.from("KUAIZI\u00a0REMIT");
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { AuthRepository } from '@/modules/auth/repository/AuthRepository';
import type { CurrentUser } from '@/modules/profile/domain/CurrentUser';
import request, { UnauthorizedError } from '@/request/http';
import { sessionService } from '@/shared/session/application/SessionService';
import { formatAmount, formatRemitTimestamp } from './previewOrder';
import { isRemittanceAmountAllowed, parseRemittanceAmountMinor, remittanceAmountError } from './remittanceAmount';
import { canUseApplePay, completeApplePay, isApplePayDevice, requestApplePayToken } from './applePay';
import { pendingPaymentReturn } from './paymentReturn';
import { downloadMemberData } from './memberDataExport';
import RemitInbox from './RemitInbox.vue';
import RemitSupportConversation from './RemitSupportConversation.vue';
import RemitHelp from './RemitHelp.vue';
import { useSupportChat } from './useSupportChat';
import RemitCoupons from './RemitCoupons.vue';
import RemitCouponOffer from './RemitCouponOffer.vue';
import RemitOrders from './RemitOrders.vue';
import RemitOrderConfirmation from './RemitOrderConfirmation.vue';
import type { FundingCard } from './fundingCard';
import RemitMaterials from './RemitMaterials.vue';
import RemitTickets from './RemitTickets.vue';
import RemitKyc from './RemitKyc.vue';
import RemitPayoutAccounts from './RemitPayoutAccounts.vue';
import RemitEmptyState from './RemitEmptyState.vue';
import ChoiceSheet from '@/components/choice-sheet/ChoiceSheet.vue';
import {
  bankRecipientRelationships, listPayoutAccounts, listSavedBankCards,
  type BankCardInput, type BankRecipient, type BankRecipientRelationship, type PayoutAccount, type SavedBankCard, type SavedBankCardPage,
} from './payoutAccounts';
import { showWechatPayoutGuide } from './wechatPayoutGuide';
import type { MemberCoupon } from './memberCoupon';
import { declarationError, emptyDeclaration, fundSources, transferPurposes, type RemittanceDeclaration } from './remittanceDeclaration';
import { pendingNotice, syncMemberPush } from './memberPush';
import { useRemitLoading } from './useRemitLoading';

interface PaymentCharges {
  channel_fee_minor: number;
  total_payable_minor: number;
}

interface QuoteEstimate extends PaymentCharges {
  record_no: string;
  principal_minor: number;
  payment_method: 'sepa' | 'applePay' | 'card' | 'ideal';
  payout_method: RemitDraft['payout_method'];
  mode: 'local_estimate' | 'locked';
  can_submit: boolean;
  simulated?: boolean;
  sandbox_bank_recipient?: boolean;
  bank_recipient_at_checkout?: boolean;
  expires_at?: number;
  payout_minor: number;
  rate_ten_thousandths: number;
  base_fee_minor: number;
  discount_minor: number;
  payment_options?: Partial<Record<QuoteEstimate['payment_method'], PaymentCharges>>;
  eta: string;
  payment_notice: string;
}

interface MemberRemittanceSummary {
  simulated?: boolean;
  monthly_sent_principal_minor: number;
  remaining_limit_minor: number | null;
}

const auth = new AuthRepository();
const props = defineProps<{
  pageVisible: boolean;
  allowLocalLogin: boolean;
  initialMember?: CurrentUser;
}>();
const member = ref<CurrentUser>();
const email = ref('');
const password = ref('');
const amount = ref('100');
const paymentOptions = [
  { value: 'sepa', label: 'SEPA 银行转账', icon: '€' },
  { value: 'applePay', label: 'Apple Pay', icon: '付' },
  { value: 'card', label: '借记卡 / 信用卡' },
  { value: 'ideal', label: 'iDEAL', icon: '€' },
] as const;
const paymentMethod = ref<QuoteEstimate['payment_method']>('sepa');
const paymentEditor = ref<QuoteEstimate['payment_method']>();
const applePayDevice = isApplePayDevice();
const applePayAvailable = ref(false);
const payoutMethods = [
  { label: '银行卡收款', value: 'bank' },
  { label: '微信收款', value: 'wechat' },
] as const;
const payoutMethod = ref<(typeof payoutMethods)[number]['value']>('bank');
const payoutMethodChoiceOpen = ref(false);
const quote = ref<QuoteEstimate>();
const quoteExpired = ref(false);
const paymentComparison = computed(() => paymentOptions.filter(method =>
  (method.value !== 'applePay' || applePayDevice)
  && (method.value !== 'ideal' || quote.value?.payment_options?.ideal || paymentMethod.value === 'ideal'),
).map((method) => {
  const result = quote.value;
  const quoted = result?.payment_method === method.value;
  return {
    ...method,
    charges: quoted ? result : result?.payment_options?.[method.value],
    estimated: !quoted || quoteExpired.value || !result?.can_submit,
  };
}));
const paymentCaution = computed(() => {
  const result = quote.value;
  if (!quoteExpired.value && result?.payment_method === paymentEditor.value && result?.payment_notice) {
    return result.payment_notice;
  }
  return '换用其他付款方式时会重新报价。';
});
const canSwitchToIdeal = computed(() => {
  const result = quote.value;
  return Boolean(result && !result.can_submit && result.payment_method !== 'ideal' && result.payment_options?.ideal);
});
const quoteActionLabel = computed(() => {
  if (!quote.value) return '开始汇款';
  if (canSwitchToIdeal.value) return '选择付款方式';
  return quote.value.can_submit && !quoteExpired.value ? '开始汇款' : '重新报价';
});
const declaration = ref(emptyDeclaration());
const declarationEditor = ref<{ form: RemittanceDeclaration; quote?: QuoteEstimate }>();
const bankRelationships = ['01', '04', '03', '02', '12'] as const;
type BankPayoutSelection = {
  relationship: BankRecipientRelationship;
  form: BankCardInput;
  cards: SavedBankCardPage;
  selected: string;
};
const payoutSelection = ref<{ quote: QuoteEstimate; accounts: PayoutAccount[]; selected: string; bank?: BankPayoutSelection }>();
const confirmation = ref<{
  quote: QuoteEstimate;
  accountLabel: string;
  account?: PayoutAccount;
  bankRecipient?: BankRecipient;
  savedBankCard?: SavedBankCard;
  savedBankPage?: number;
  declaration: RemittanceDeclaration;
}>();
const busy = ref(false);
const inboxOpen = ref(false);
const quoting = ref(false);
/** 输入金额后自动试算（不弹加载层），对应原型“输入即显示收款金额”。 */
const autoQuoting = ref(false);
let autoQuoteTimer: ReturnType<typeof setTimeout> | undefined;
const receiveAmountText = computed(() => {
  if (quote.value) return formatAmount(quote.value.payout_minor);
  return autoQuoting.value ? '计算中…' : '—';
});
const targetNotice = ref<string>();
const chatOpen = ref(false);
const chatOrdersOpen = ref(false);
const chatOrderView = ref<InstanceType<typeof RemitOrders>>();
const chatVisible = computed(() => chatOpen.value && !chatOrdersOpen.value);
const supportOrder = ref<string>();
const helpOpen = ref(false);
const couponsOpen = ref(false);
const ordersOpen = ref(false);
const profileOpen = ref(false);
const payoutAccountsOpen = ref(false);
const wechatPayoutSelection = computed(() => payoutSelection.value?.quote.payout_method === 'wechat');
const payoutAccountsView = ref<InstanceType<typeof RemitPayoutAccounts>>();
const accountSummary = ref<MemberRemittanceSummary>();
const accountSummaryLoading = ref(false);
const settingsOpen = ref(false);
const settingsDetail = ref<'fraud' | 'data'>();
const accountDataPath = ref<string>();
const accountDataDownloaded = ref(false);
const closingAccount = ref(false);
useRemitLoading(() => closingAccount.value && props.pageVisible);
const appVersion = computed(() => settingsOpen.value ? uni.getAppBaseInfo?.()?.appVersion : undefined);
const materialsView = ref<InstanceType<typeof RemitMaterials>>();
const materialTarget = ref<string>();
const orderDetail = ref(false);
const returnOrder = ref<string>();
const paymentReturnAttempt = ref<string>();
const orderView = ref<InstanceType<typeof RemitOrders>>();
const kycView = ref<InstanceType<typeof RemitKyc>>();
const visibleOrderView = computed(() => {
  if (chatOrdersOpen.value) return chatOrderView.value;
  if (!chatOpen.value && !materialTarget.value) return orderView.value;
});
const kycOpen = ref(false);
const noticeTicket = ref<string>();
const selectedCoupon = ref<MemberCoupon | null>(null);
const homeOffer = ref<MemberCoupon>();
const claimingOffer = ref(false);
const offerError = ref('');
const dismissedOffers = new Set<string>();
let offerRequest = 0;
const error = ref('');
let quoteRevision = 0;
const inbox = ref<InstanceType<typeof RemitInbox>>();
const inboxCount = ref(0);
const announcement = ref<string | null>(null);
let inboxRequest = 0;
let announcementRequest = 0;

const nonOrderPageOpen = computed(() =>
  inboxOpen.value || chatOpen.value || helpOpen.value || couponsOpen.value || noticeTicket.value ||
  kycOpen.value || materialTarget.value || settingsOpen.value || payoutAccountsOpen.value
  || Boolean(confirmation.value || payoutSelection.value || paymentEditor.value || declarationEditor.value),
);
const subPageOpen = computed(() => nonOrderPageOpen.value || ordersOpen.value);
const onHome = computed(() => Boolean(member.value) && !subPageOpen.value && !profileOpen.value);
watch(onHome, (active) => {
  if (!active) payoutMethodChoiceOpen.value = false;
});
const inboxVisible = computed(() => inboxOpen.value && !ordersOpen.value && !noticeTicket.value && !materialTarget.value);
useRemitLoading(() => quoting.value && (onHome.value || Boolean(paymentEditor.value)) && props.pageVisible);
const onCouponHome = computed(() => onHome.value && props.pageVisible);
const showAccountSummary = computed(() => Boolean(member.value) && profileOpen.value && !subPageOpen.value && props.pageVisible);
const onOrderTab = computed(() => ordersOpen.value && !chatOpen.value && !inboxOpen.value && !orderDetail.value && !materialTarget.value);
const showTabs = computed(() => Boolean(member.value) && (!subPageOpen.value || onOrderTab.value));
const showBack = computed(() => (subPageOpen.value && !onOrderTab.value) || (!member.value && !busy.value));
const usesFigmaSurface = computed(() => Boolean(
  !chatVisible.value && !materialTarget.value && (paymentEditor.value || declarationEditor.value || payoutSelection.value || confirmation.value
    || payoutAccountsOpen.value || (!chatOrdersOpen.value && kycOpen.value) || visibleOrderView.value?.usesFigmaSurface),
));
const usesReferenceSurface = computed(() => {
  if (usesFigmaSurface.value || chatVisible.value) return false;
  return chatOrdersOpen.value || ordersOpen.value || inboxOpen.value || Boolean(materialTarget.value || noticeTicket.value) || helpOpen.value || settingsOpen.value
    || (profileOpen.value && !subPageOpen.value);
});

const sessionTabs = [
  { key: 'home', label: '首页', icon: '/static/remit/tab-home.svg' },
  { key: 'orders', label: '订单', icon: '/static/remit/tab-orders.svg' },
  { key: 'profile', label: '我的', icon: '/static/remit/tab-profile.svg' },
] as const;
type SessionTab = (typeof sessionTabs)[number]['key'];
const activeTab = computed<SessionTab>(() => ordersOpen.value ? 'orders' : profileOpen.value ? 'profile' : 'home');

const pageTitle = computed(() => {
  if (paymentEditor.value) return '付款方式';
  if (declarationEditor.value) return '补充汇款信息';
  if (payoutSelection.value || payoutAccountsOpen.value) return '人民币到账方式';
  if (confirmation.value) {
    return confirmation.value.quote.simulated ? '确认模拟汇款' : '确认并付款';
  }
  if (chatOrdersOpen.value) {
    return supportOrder.value || chatOrderView.value?.detailOpen ? chatOrderView.value?.detailTitle ?? '订单详情' : '汇款订单';
  }
  if (chatVisible.value) return '筷子闪汇客服';
  if (materialTarget.value) return materialsView.value?.pageTitle ?? '订单需要处理';
  if (helpOpen.value) return '帮助与客服';
  if (couponsOpen.value) return '我的优惠券';
  if (noticeTicket.value) return '客服回复';
  if (ordersOpen.value) return orderDetail.value ? orderView.value?.detailTitle ?? '订单详情' : '汇款订单';
  if (inboxOpen.value) return '消息通知';
  if (kycOpen.value) return '身份认证';
  if (settingsDetail.value === 'fraud') return '反诈安全中心';
  if (settingsDetail.value === 'data') return '个人数据下载';
  if (settingsOpen.value) return '设置';
  if (profileOpen.value) return '我的';
  return member.value ? '汇款报价' : props.allowLocalLogin ? '测试账号登录' : '获取会话';
});
const { live, messages, refresh, refreshView, send, sending, status, unread } = useSupportChat(
  () => chatVisible.value && props.pageVisible,
  {
    listen: () => Boolean(member.value),
    expired: expire,
    notificationsChanged: refreshNotifications,
    couponsChanged: () => { void refreshHomeOffer(); },
  },
);

const accountLinks = computed(() => [
  {
    label: '我的人民币到账方式',
    description: '查看已核验的微信和银行卡',
    icon: '/static/remit/bank-card.svg',
    open: () => { payoutAccountsOpen.value = true; },
  },
  {
    label: '我的优惠',
    description: '领取优惠或兑换优惠码',
    icon: '/static/remit/coupon.svg',
    open: () => { couponsOpen.value = true; },
  },
  {
    label: '身份与汇款额度',
    description: '查询身份与汇款权限',
    icon: '/static/remit/identity.svg',
    open: () => { kycOpen.value = true; },
  },
  {
    label: '账户安全',
    description: '账户设置及服务协议',
    icon: '/static/remit/shield.svg',
    open: () => { settingsOpen.value = true; },
  },
  {
    label: '帮助与客服',
    description: '常见问题与客服留言',
    icon: '/static/remit/support.svg',
    open: () => { helpOpen.value = true; },
    badge: unread.value || undefined,
  },
  {
    label: '消息通知',
    description: '查看订单和服务消息',
    icon: '/static/remit/mail.svg',
    open: () => { inboxOpen.value = true; },
    badge: inboxCount.value || undefined,
  },
]);

const emit = defineEmits<{ back: []; terms: []; privacy: [] }>();

function selectTab(tab: SessionTab) {
  if (tab === activeTab.value) return;
  profileOpen.value = tab === 'profile';
  ordersOpen.value = tab === 'orders';
  orderDetail.value = false;
  returnOrder.value = undefined;
}

function startAnotherRemit() {
  inboxOpen.value = false;
  targetNotice.value = undefined;
  selectTab('home');
}

function leaveKycForHome() {
  kycOpen.value = false;
  selectTab('home');
}

function back() {
  if (payoutMethodChoiceOpen.value) {
    payoutMethodChoiceOpen.value = false;
    return;
  }
  if ((settingsOpen.value || paymentEditor.value) && busy.value) return;
  if (paymentEditor.value || declarationEditor.value) {
    paymentEditor.value = undefined;
    declarationEditor.value = undefined;
    error.value = '';
  } else if (payoutAccountsOpen.value) {
    if (payoutAccountsView.value?.back()) return;
    payoutAccountsOpen.value = false;
    if (payoutSelection.value) void confirmOrder(payoutSelection.value.quote);
  } else if (payoutSelection.value) {
    payoutSelection.value = undefined;
    error.value = '';
  } else if (confirmation.value) {
    if (busy.value) {
      return;
    }
    if (!confirmation.value.quote.expires_at || confirmation.value.quote.expires_at * 1000 <= Date.now()) {
      quote.value = undefined;
    }
    confirmation.value = undefined;
    error.value = '';
  } else if (homeOffer.value && onCouponHome.value) {
    dismissHomeOffer();
  } else if (chatOrdersOpen.value) {
    if (supportOrder.value || !chatOrderView.value?.back()) chatOrdersOpen.value = false;
  } else if (chatOpen.value) {
    chatOpen.value = false;
    supportOrder.value = undefined;
  } else if (helpOpen.value) {
    helpOpen.value = false;
  } else if (couponsOpen.value) {
    couponsOpen.value = false;
    if (!profileOpen.value) selectedCoupon.value = null;
  } else if (noticeTicket.value) {
    noticeTicket.value = undefined;
  } else if (materialTarget.value) {
    if (!materialsView.value?.back()) closeMaterials();
  } else if (ordersOpen.value) {
    if (orderView.value?.closeSimulationChoice()) return;
    if (inboxOpen.value) {
      ordersOpen.value = false;
      orderDetail.value = false;
      returnOrder.value = undefined;
    } else {
      returnOrder.value = undefined;
      if (!orderView.value?.back()) ordersOpen.value = false;
    }
  } else if (inboxOpen.value) {
    inboxOpen.value = false;
    targetNotice.value = undefined;
  } else if (kycOpen.value) {
    if (!kycView.value?.closeProfileChoice()) kycOpen.value = false;
  } else if (settingsDetail.value) {
    settingsDetail.value = undefined;
    error.value = '';
  } else if (settingsOpen.value) {
    settingsOpen.value = false;
    error.value = '';
  } else if (profileOpen.value) {
    profileOpen.value = false;
  } else if (!member.value && !busy.value) {
    emit('back');
  }
}

function closeMaterials() {
  materialTarget.value = undefined;
  if (orderDetail.value) void orderView.value?.refreshStoredDetail();
}

function supportForOrder(reference: string) {
  supportOrder.value = reference;
  chatOpen.value = true;
}

defineExpose({
  back,
  refreshSupport: () => {
    if (member.value) {
      void refreshView();
      refreshNotifications();
      syncMemberPush();
    }
  },
});

function refreshNotifications() {
  const token = sessionService.getToken();
  if (!token || !props.pageVisible) return;
  if (inbox.value) {
    inbox.value.refresh();
    return;
  }
  const id = ++inboxRequest;
  void request.get<{ unread_count: number }>('app/notifications/unread', {}, { handleUnauthorized: false })
    .then(result => {
      if (id === inboxRequest && !inboxOpen.value && sessionService.getToken() === token) inboxCount.value = result.unread_count;
    })
    .catch(error => {
      if (sessionService.getToken() === token && error instanceof UnauthorizedError) expire();
    });
}

watch(member, (profile) => {
  if (profile) {
    refreshNotifications();
    syncMemberPush();
  }
});

watch(showAccountSummary, async (visible, _, onCleanup) => {
  const token = sessionService.getToken();
  if (!visible || !token) return;

  let active = true;
  onCleanup(() => { active = false; });
  const isCurrent = () => active && sessionService.getToken() === token;
  accountSummaryLoading.value = true;
  try {
    const summary = await request.get<MemberRemittanceSummary>('app/remittance/orders/summary', {}, { handleUnauthorized: false });
    if (isCurrent()) accountSummary.value = summary;
  } catch (reason) {
    if (!isCurrent()) return;
    accountSummary.value = undefined;
    if (reason instanceof UnauthorizedError) expire();
  } finally {
    if (isCurrent()) accountSummaryLoading.value = false;
  }
});

watch([pendingPaymentReturn, member, () => props.pageVisible, busy, nonOrderPageOpen], () => {
  const target = pendingPaymentReturn.value;
  if (!target || !member.value || !props.pageVisible || busy.value || nonOrderPageOpen.value) return;
  pendingPaymentReturn.value = undefined;
  paymentReturnAttempt.value = target.attempt;
  returnOrder.value = target.reference;
  profileOpen.value = false;
  orderDetail.value = false;
  ordersOpen.value = true;
}, { immediate: true });

watch([pendingNotice, member, () => props.pageVisible, busy, subPageOpen, ordersOpen], () => {
  if (!pendingNotice.value || !member.value || !props.pageVisible || busy.value) return;
  if (ordersOpen.value) return;
  if (subPageOpen.value && !inboxOpen.value) return;
  targetNotice.value = pendingNotice.value;
  pendingNotice.value = undefined;
  inboxOpen.value = true;
}, { immediate: true });

async function refreshHomeOffer() {
  const token = sessionService.getToken();
  if (!token || !onCouponHome.value || claimingOffer.value || homeOffer.value) return;
  const id = ++offerRequest;
  try {
    const { offer } = await request.get<{ offer: MemberCoupon | null }>(
      'app/coupons/home-offer', {}, { handleUnauthorized: false },
    );
    if (id === offerRequest && onCouponHome.value && sessionService.getToken() === token
      && offer && !dismissedOffers.has(offer.id)) {
      homeOffer.value = offer;
    }
  } catch (reason) {
    if (id === offerRequest && sessionService.getToken() === token && reason instanceof UnauthorizedError) expire();
  }
}

watch(onCouponHome, (active) => {
  if (active) {
    void refreshHomeOffer();
    refreshAnnouncement();
  } else {
    offerRequest++;
    announcementRequest++;
  }
});

function refreshAnnouncement() {
  const token = sessionService.getToken();
  const revision = ++announcementRequest;
  void request.get<{ announcement: string | null }>('app/remittance/announcement', {}, { handleUnauthorized: false })
    .then(result => {
      if (revision === announcementRequest && sessionService.getToken() === token) {
        announcement.value = result.announcement;
      }
    })
    .catch(error => {
      if (revision === announcementRequest && sessionService.getToken() === token && error instanceof UnauthorizedError) {
        expire();
      }
    });
}

function dismissHomeOffer() {
  if (!homeOffer.value || claimingOffer.value) return;
  dismissedOffers.add(homeOffer.value.id);
  homeOffer.value = undefined;
  offerError.value = '';
}

async function claimHomeOffer() {
  const coupon = homeOffer.value;
  const token = sessionService.getToken();
  if (!coupon || !token || claimingOffer.value) return;
  claimingOffer.value = true;
  offerError.value = '';
  try {
    await request.post(`app/coupons/${encodeURIComponent(coupon.id)}/claim`, {}, { handleUnauthorized: false });
    if (sessionService.getToken() !== token) return;
    homeOffer.value = undefined;
    dismissedOffers.add(coupon.id);
    uni.showToast({ title: '已领取，可在我的优惠券查看', icon: 'none' });
  } catch (reason) {
    if (sessionService.getToken() !== token) return;
    if (reason instanceof UnauthorizedError) expire();
    else offerError.value = reason instanceof Error ? reason.message : '领取失败，请重试';
  } finally {
    if (sessionService.getToken() === token) claimingOffer.value = false;
  }
}

function selectCoupon(coupon: MemberCoupon) {
  selectedCoupon.value = coupon;
  couponsOpen.value = false;
  profileOpen.value = false;
}

function openTicket(id: string) {
  noticeTicket.value = id;
}

function openNoticeOrder(reference: string) {
  returnOrder.value = reference;
  orderDetail.value = true;
  ordersOpen.value = true;
}

function openNoticeMaterial(reference: string) {
  materialTarget.value = reference;
}

watch([amount, paymentMethod, payoutMethod, selectedCoupon], () => {
  quoteRevision++;
  quote.value = undefined;
  confirmation.value = undefined;
  error.value = '';
}, { flush: 'sync' });

watch([amount, paymentMethod, payoutMethod, selectedCoupon, member, onHome, busy], scheduleAutoQuote, { immediate: true });
watch(quoteExpired, (expired) => {
  // 首页上的报价过期后自动刷新，保持收款金额可用。
  if (expired) scheduleAutoQuote();
});
onUnmounted(() => clearTimeout(autoQuoteTimer));

watch(quote, (result, _, onCleanup) => {
  quoteExpired.value = false;
  if (!result?.expires_at) return;
  const remaining = result.expires_at * 1000 - Date.now();
  if (remaining <= 0) {
    quoteExpired.value = true;
    return;
  }
  const timer = setTimeout(() => { quoteExpired.value = true; }, remaining);
  onCleanup(() => clearTimeout(timer));
}, { flush: 'sync' });

async function perform(action: () => Promise<void>) {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  try {
    await action();
  } catch (reason) {
    if (reason instanceof UnauthorizedError) expire();
    error.value = reason instanceof Error ? reason.message : '操作失败，请稍后再试。';
  } finally {
    busy.value = false;
  }
}

function downloadAccountData() {
  return perform(async () => {
    const token = sessionService.getToken();
    const path = await downloadMemberData();
    if (token !== sessionService.getToken()) return;
    accountDataPath.value = path;
    accountDataDownloaded.value = true;
  });
}

// #ifdef APP-PLUS
function openAccountData() {
  if (!accountDataPath.value) return;
  plus.runtime.openFile(accountDataPath.value, {}, () => {
    error.value = '无法打开 JSON 文件，请在系统文件管理中打开已下载的文件';
  });
}
// #endif

function clearSession() {
  sessionService.clearAuthSession();
  member.value = undefined;
  quote.value = undefined;
  paymentEditor.value = undefined;
  payoutMethodChoiceOpen.value = false;
  declaration.value = emptyDeclaration();
  declarationEditor.value = undefined;
  payoutSelection.value = undefined;
  confirmation.value = undefined;
  inboxOpen.value = false;
  inboxCount.value = 0;
  targetNotice.value = undefined;
  pendingNotice.value = undefined;
  inboxRequest++;
  announcementRequest++;
  announcement.value = null;
  chatOpen.value = false;
  chatOrdersOpen.value = false;
  supportOrder.value = undefined;
  helpOpen.value = false;
  couponsOpen.value = false;
  ordersOpen.value = false;
  profileOpen.value = false;
  payoutAccountsOpen.value = false;
  accountSummary.value = undefined;
  accountSummaryLoading.value = false;
  settingsOpen.value = false;
  settingsDetail.value = undefined;
  accountDataPath.value = undefined;
  accountDataDownloaded.value = false;
  materialTarget.value = undefined;
  orderDetail.value = false;
  returnOrder.value = undefined;
  kycOpen.value = false;
  noticeTicket.value = undefined;
  homeOffer.value = undefined;
  claimingOffer.value = false;
  offerError.value = '';
  dismissedOffers.clear();
  offerRequest++;
  selectedCoupon.value = null;
}

function expire() {
  clearSession();
  if (!props.allowLocalLogin) emit('back');
  error.value = '登录状态已过期，请重新登录';
}

function login() {
  return perform(async () => {
    const result = await auth.loginLocal(email.value.trim(), password.value);
    sessionService.setToken(result.token);
    sessionService.setCurrentUser(result.member);
    member.value = result.member;
    password.value = '';
  });
}

function logout() {
  return perform(async () => {
    await auth.logoutLocal();
    clearSession();
    if (!props.allowLocalLogin) emit('back');
  });
}

function confirmClosure() {
  return perform(async () => {
    const simulation = member.value?.simulation_mode === true;
    const accepted = await new Promise<boolean>((resolve, reject) => {
      uni.showModal({
        title: simulation ? '确认模拟注销？' : '确认注销账号？',
        content: simulation ? '本次测试会退出登录，测试账号可以重新登录。' : '注销后将退出登录，此账号无法再次登录。请先处理未完成的汇款和退款。',
        confirmText: simulation ? '开始模拟' : '确认注销',
        success: ({ confirm }) => resolve(confirm),
        fail: () => reject(new Error('无法打开注销确认，请重试')),
      });
    });
    if (!accepted) return;

    closingAccount.value = true;
    try {
      const result = await request.post<{ execution_status: string; simulated?: boolean }>(
        'app/account/closure', { confirm: true }, { handleUnauthorized: false },
      );
      if (result?.execution_status !== 'completed') throw new Error('注销结果尚未确认，请稍后再次查看');
      clearSession();
      if (!props.allowLocalLogin) emit('back');
      uni.showToast({ title: result.simulated ? '模拟注销完成' : '账号已注销', icon: 'none' });
    } finally {
      closingAccount.value = false;
    }
  });
}

async function requestQuote(method: QuoteEstimate['payment_method'], silent = false) {
  const principal = parseRemittanceAmountMinor(amount.value);
  if (!isRemittanceAmountAllowed(principal)) {
    throw new Error(remittanceAmountError);
  }
  const flag = silent ? autoQuoting : quoting;
  flag.value = true;
  try {
    const result = await request.post<QuoteEstimate>('app/remittance/quotes', {
      principal_minor: principal,
      payment_method: method,
      payout_method: payoutMethod.value,
      coupon_id: selectedCoupon.value ? Number(selectedCoupon.value.id) : null,
    }, { handleUnauthorized: false });
    if (result.payment_method !== method || (result.mode === 'local_estimate' && result.can_submit)
      || (result.mode === 'locked' && !result.expires_at)) {
      throw new Error('暂时无法显示报价，请稍后重试。');
    }
    return result;
  } finally {
    flag.value = false;
  }
}

function scheduleAutoQuote() {
  clearTimeout(autoQuoteTimer);
  if (!member.value || !onHome.value || busy.value) return;
  if (quote.value && quoteExpired.value) {
    quoteRevision++;
    quote.value = undefined;
  }
  if (quote.value) return;
  if (!isRemittanceAmountAllowed(parseRemittanceAmountMinor(amount.value))) return;
  autoQuoteTimer = setTimeout(() => { void autoEstimate(); }, 600);
}

async function autoEstimate() {
  if (busy.value || quoting.value || autoQuoting.value || quote.value || !member.value || !onHome.value) return;
  const revision = quoteRevision;
  try {
    const result = await requestQuote(paymentMethod.value, true);
    if (revision === quoteRevision && member.value) quote.value = result;
  } catch (reason) {
    if (revision !== quoteRevision) return;
    if (reason instanceof UnauthorizedError) expire();
    else error.value = reason instanceof Error ? reason.message : '暂时无法显示报价，请稍后重试。';
  }
}

function estimate() {
  return perform(async () => {
    const revision = quoteRevision;
    try {
      const result = await requestQuote(paymentMethod.value);
      if (revision === quoteRevision && member.value) {
        quote.value = result;
      }
    } catch (reason) {
      if (revision === quoteRevision) quote.value = undefined;
      throw reason;
    }
  });
}

function continueQuote() {
  const result = quote.value;
  if (result?.can_submit && result.expires_at && result.expires_at * 1000 > Date.now()) {
    return confirmOrder(result);
  }
  if (canSwitchToIdeal.value) {
    openPaymentEditor();
    paymentEditor.value = 'ideal';
    return;
  }
  clearTimeout(autoQuoteTimer);
  return estimate().then(() => {
    // 原型按钮直接“开始汇款”：报价可提交时接着进入下单。
    const fresh = quote.value;
    if (!result && fresh?.can_submit && fresh.expires_at && fresh.expires_at * 1000 > Date.now()) return confirmOrder(fresh);
  });
}

function openPayoutMethodChoice() {
  if (busy.value) return;
  uni.hideKeyboard();
  payoutMethodChoiceOpen.value = true;
}

async function selectPayoutMethod(value: string) {
  if (!payoutMethodChoiceOpen.value || busy.value) return;
  const selected = payoutMethods.find(method => method.value === value);
  if (!selected) return;
  payoutMethod.value = selected.value;
  payoutMethodChoiceOpen.value = false;
}

function openPaymentEditor() {
  error.value = '';
  applePayAvailable.value = canUseApplePay();
  paymentEditor.value = paymentMethod.value === 'applePay' && !applePayAvailable.value ? 'sepa' : paymentMethod.value;
}

function savePaymentMethod() {
  const method = paymentEditor.value;
  if (!method || busy.value) return;
  if (method === 'applePay' && !canUseApplePay()) {
    applePayAvailable.value = false;
    error.value = '请在钱包中添加可用的银行卡，或更换付款方式。';
    return;
  }
  if (!quote.value || method === paymentMethod.value) {
    paymentMethod.value = method;
    paymentEditor.value = undefined;
    error.value = '';
    return;
  }
  return perform(async () => {
    const revision = quoteRevision;
    const previous = confirmation.value;
    const result = await requestQuote(method);
    if (revision !== quoteRevision || !member.value || paymentEditor.value !== method) return;

    paymentMethod.value = method;
    quote.value = result;
    if (previous && result.can_submit && !quoteExpired.value
      && usesBankRecipient(previous.quote) === usesBankRecipient(result)
      && Boolean(previous.quote.sandbox_bank_recipient) === Boolean(result.sandbox_bank_recipient)) {
      confirmation.value = { ...previous, quote: result };
    }
    paymentEditor.value = undefined;
  });
}

function openDeclaration(locked?: QuoteEstimate) {
  error.value = '';
  declarationEditor.value = { form: { ...declaration.value }, quote: locked };
}

function setDeclarationChoice(field: 'purpose' | 'source_of_funds', value: string) {
  if (!declarationEditor.value) return;
  declarationEditor.value.form[field] = value;
  error.value = '';
}

function saveDeclaration() {
  const editor = declarationEditor.value;
  if (!editor) return;
  const problem = declarationError(editor.form);
  if (problem) {
    error.value = problem;
    return;
  }
  declaration.value = editor.form;
  declarationEditor.value = undefined;
  error.value = '';
  if (editor.quote) void confirmOrder(editor.quote);
}

function usesBankRecipient(quote: QuoteEstimate): boolean {
  return quote.bank_recipient_at_checkout === true || quote.sandbox_bank_recipient === true;
}

function confirmOrder(locked: QuoteEstimate) {
  return perform(async () => {
    if (!locked.expires_at || locked.expires_at * 1000 <= Date.now()) {
      throw new Error('锁汇已过期，请重新报价');
    }
    if (declarationError(declaration.value)) {
      openDeclaration(locked);
      return;
    }
    const token = sessionService.getToken();
    const prior = payoutSelection.value?.bank;
    const priorConfirmation = confirmation.value?.quote.record_no === locked.record_no ? confirmation.value : undefined;
    const priorCard = priorConfirmation?.savedBankCard;
    const priorRecipient = priorConfirmation?.bankRecipient;
    const saved = !usesBankRecipient(locked) ? undefined
      // 微信到账每次填写收款人姓名和微信绑定手机号，不复用银联常用收款人。
      : locked.payout_method === 'wechat' ? { list: [], page: 1, total_pages: 0 }
      : await listSavedBankCards(prior?.cards.page ?? priorConfirmation?.savedBankPage);
    const accounts = saved ? [] : await listPayoutAccounts(locked.payout_method);
    if (sessionService.getToken() !== token || quote.value?.record_no !== locked.record_no) return;
    if (locked.expires_at * 1000 <= Date.now()) {
      throw new Error('锁汇已过期，请重新报价');
    }
    const current = payoutSelection.value?.selected || confirmation.value?.account?.reference;
    const selectedCard = prior?.selected ?? priorCard?.reference;
    payoutSelection.value = {
      quote: locked,
      accounts,
      selected: accounts.find(account => account.reference === current)?.reference ?? accounts[0]?.reference ?? '',
      bank: saved ? {
        relationship: prior?.relationship ?? priorRecipient?.relationship ?? '01',
        form: prior?.form ?? {
          first_name: priorRecipient?.first_name ?? '', last_name: priorRecipient?.last_name ?? '',
          account: priorRecipient?.account ?? '', phone: priorRecipient?.phone ?? '',
        },
        cards: saved,
        selected: saved.list.find(card => card.reference === selectedCard)?.reference ?? '',
      } : undefined,
    };
  });
}

function changeSavedBankPage(direction: number) {
  return perform(async () => {
    const bank = payoutSelection.value?.bank;
    if (!bank) return;
    const page = bank.cards.page + direction;
    if (page < 1 || page > bank.cards.total_pages) return;
    const cards = await listSavedBankCards(page);
    if (payoutSelection.value?.bank !== bank) return;
    bank.cards = cards;
    bank.selected = '';
  });
}

function selectBankRelationship(relationship: BankPayoutSelection['relationship']) {
  const bank = payoutSelection.value?.bank;
  if (!bank || busy.value) return;
  bank.relationship = relationship;
  error.value = '';
}

/** 在“管理收款人”里点一下收款人：选中、关闭管理页，并回到选择页回填。 */
function pickManagedRecipient(reference: string, page?: number) {
  const selection = payoutSelection.value;
  if (!selection || busy.value) return;
  if (selection.bank) {
    selection.bank.selected = reference;
    if (page) selection.bank.cards = { ...selection.bank.cards, page };
  } else {
    selection.selected = reference;
  }
  error.value = '';
  payoutAccountsOpen.value = false;
  void confirmOrder(selection.quote);
}

function selectSavedBankCard(reference: string) {
  const bank = payoutSelection.value?.bank;
  if (!bank || busy.value) return;
  bank.selected = reference;
  error.value = '';
}

function confirmSelectedPayout() {
  return perform(async () => {
    const selection = payoutSelection.value;
    const account = selection?.accounts.find(item => item.reference === selection.selected);
    if (!selection || (!account && !selection.bank)) return;
    const locked = selection.quote;
    if (quote.value?.record_no !== locked.record_no || !locked.expires_at || locked.expires_at * 1000 <= Date.now()) {
      throw new Error('锁汇已过期，请返回并重新报价');
    }
    const bank = selection.bank;
    const savedBankCard = bank?.cards.list.find(card => card.reference === bank.selected);
    let bankRecipient: BankRecipient | undefined;
    let accountLabel = account?.label ?? '';
    if (savedBankCard) {
      accountLabel = `${savedBankCard.last_name} ${savedBankCard.first_name} · ${bankRecipientRelationships[savedBankCard.relationship]} · ${savedBankCard.masked_account}`;
    }
    if (bank && !savedBankCard) {
      const wechat = locked.payout_method === 'wechat';
      const phone = bank.form.phone.trim();
      const input: BankRecipient = {
        first_name: bank.form.first_name.trim(),
        last_name: bank.form.last_name.trim(),
        // 雅本微信到账的账号即收款人微信绑定的 +86 手机号。
        account: wechat ? phone : bank.form.account.replace(/\s/g, ''),
        phone,
        relationship: bank.relationship,
      };
      if (wechat && (!input.first_name || !input.last_name || !/^1[0-9]{10}$/.test(input.phone))) {
        throw new Error('请填写与微信实名一致的收款人姓名和微信绑定手机号');
      }
      if (!wechat && (!input.first_name || !input.last_name || !/^[0-9]{12,25}$/.test(input.account) || !/^1[0-9]{10}$/.test(input.phone))) {
        throw new Error('请核对持卡人姓名、银联卡号和收款手机号');
      }
      bankRecipient = input;
      accountLabel = wechat
        ? `${input.last_name}${input.first_name} · ${bankRecipientRelationships[input.relationship]} · 微信 ${input.phone.slice(0, 3)}****${input.phone.slice(-4)}`
        : `${input.last_name} ${input.first_name} · ${bankRecipientRelationships[input.relationship]} · ****${input.account.slice(-4)}`;
    }
    confirmation.value = {
      quote: { ...locked }, accountLabel, account, bankRecipient, savedBankCard, savedBankPage: bank?.cards.page,
      declaration: { ...declaration.value, explanation: declaration.value.explanation.trim() },
    };
    payoutSelection.value = undefined;
  });
}

function submitOrder(fundingCard?: FundingCard) {
  return perform(async () => {
    const selected = confirmation.value;
    if (!selected || quote.value?.record_no !== selected.quote.record_no) {
      return;
    }
    const locked = selected.quote;
    if (locked.mode !== 'locked' || !locked.can_submit || !locked.expires_at || locked.expires_at * 1000 <= Date.now()) {
      throw new Error('报价已过期，请返回重新报价');
    }
    const applePay = !locked.simulated && locked.payment_method === 'applePay';
    const memberToken = sessionService.getToken();
    let applePayToken: string | null = null;
    let applePayPaid = false;
    let paymentWindow: Window | null = null;
    let openedPayment = false;
    // #ifdef H5
    const sepaTransfer = locked.payment_method === 'sepa' && usesBankRecipient(locked);
    if (!locked.simulated && !applePay && !sepaTransfer) {
      paymentWindow = window.open('about:blank', '_blank');
      if (paymentWindow) paymentWindow.opener = null;
    }
    // #endif
    try {
      if (applePay) {
        applePayToken = await requestApplePayToken(locked.total_payable_minor);
        if (!applePayToken || sessionService.getToken() !== memberToken) return;
        if (locked.expires_at * 1000 <= Date.now()) throw new Error('报价已过期，请返回重新报价');
      }
      let platform = 'web';
      // #ifdef APP-PLUS
      platform = uni.getSystemInfoSync().platform === 'ios' ? 'ios' : 'android';
      // #endif
      const bankRecipient = selected.savedBankCard
        ? { reference: selected.savedBankCard.reference, revision: selected.savedBankCard.revision, platform }
        : selected.bankRecipient ? { ...selected.bankRecipient, platform } : undefined;
      const order = await request.post<{ reference: string; payment_url?: string | null; income_code?: string }>('app/remittance/orders', {
        quote_reference: locked.record_no, declaration: selected.declaration,
        ...(bankRecipient ? { bank_recipient: bankRecipient } : { payout_account: selected.account?.reference }),
        ...(selected.account?.revision ? { simulation_recipient_revision: selected.account.revision } : {}),
        ...(fundingCard ? { funding_card: fundingCard } : {}),
        ...(applePayToken ? { apple_pay_token: applePayToken } : {}),
      }, { handleUnauthorized: false });
      applePayPaid = order.income_code === '00';
      confirmation.value = undefined;
      returnOrder.value = order.reference;
      orderDetail.value = true;
      ordersOpen.value = true;
      selectedCoupon.value = null;
      quote.value = undefined;
      declaration.value = emptyDeclaration();
      if (!locked.simulated && order.payment_url) {
        await nextTick();
        openedPayment = await orderView.value?.openInitialPayment(order.reference, paymentWindow) ?? false;
      }
    } finally {
      if (applePayToken) completeApplePay(applePayPaid);
      // #ifdef H5
      if (!openedPayment) paymentWindow?.close();
      // #endif
    }
  });
}

onMounted(() => {
  if (!sessionService.getToken()) return;
  // 短信登录已从后端取得会员资料，只有从本地恢复的会话才需要重新校验。
  if (props.initialMember) {
    member.value = props.initialMember;
    return;
  }
  void perform(async () => {
    const profile = await auth.current();
    sessionService.setCurrentUser(profile);
    member.value = profile;
  });
});
</script>

<style scoped>
.remit.remit-session {
  height: 100vh;
  height: 100dvh;
  min-height: 0;
  overflow: hidden;
}
.session-content,
.session-home-layout {
  flex: 1;
  min-height: 0;
}
.session-content {
  grid-auto-rows: max-content;
  align-content: start;
  overflow-y: auto;
  overscroll-behavior-y: contain;
}
.session-home-layout {
  display: flex;
  flex-direction: column;
}
.session-home-head {
  flex-shrink: 0;
  margin: 32rpx 40rpx 0;
}
.remit-home .session-home {
  padding-top: 0;
  padding-bottom: 28rpx;
}
.session-home > .promotion:first-child {
  margin-top: 20rpx;
}
.session-home-head .home-support[disabled],
.session-home .inline-action[disabled],
.session-home .quote-coupon-row[disabled],
.session-home .home-quote-option[disabled],
.session-top .top-action[disabled],
.session-bottom .tab[disabled] {
  background: transparent;
}
.session-home-head .home-support[disabled] {
  color: #000;
}
.session-home .home-quote-option[disabled] {
  color: #242733;
}
.session-home .quote-coupon-row[disabled] {
  color: inherit;
}
.session-home .inline-action.accent[disabled],
.session-bottom .tab.active[disabled] {
  color: var(--remit-accent);
}
.session-top .top-action[disabled],
.session-bottom .tab[disabled] {
  color: #8e8e8e;
}
.session-quote-costs {
  margin-inline: 4rpx;
}
.session-quote-costs .line {
  min-height: 62rpx;
}
.home-rate-line {
  min-height: 72rpx;
  margin-top: 8rpx;
  color: #666;
  font-size: 24rpx;
}
.home-payout-line {
  padding-top: 20rpx;
  border-top: 1rpx solid #e7e7ef;
}
.quote-fee-values {
  flex-wrap: wrap;
  justify-content: flex-end;
}
.quote-coupon-row {
  width: 100%;
  padding: 0;
  background: transparent;
  color: inherit;
  font-size: inherit;
  text-align: left;
}
.quote-coupon-row .inline {
  min-width: 0;
  text-align: right;
  overflow-wrap: anywhere;
}
.quote-coupon-row .chevron {
  flex-shrink: 0;
}
.home-quote-options {
  display: grid;
  margin-top: 24rpx;
  padding: 0 24rpx;
}
.home-quote-option {
  justify-content: flex-start;
  gap: 14rpx;
  min-height: 80rpx;
  padding: 12rpx 0;
  background: transparent;
  color: #242733;
  font-size: 24rpx;
  text-align: left;
}
.home-quote-option + .home-quote-option { border-top: 1rpx solid #e7e7ef; }
.home-quote-option .quote-label {
  margin-right: auto;
  margin-bottom: 0;
}
.payment-editor .payout-selection-content,
.declaration-editor .payout-selection-content { padding: 32rpx 32rpx 0; }
.payment-editor .footer,
.declaration-editor .footer { padding-inline: 32rpx; }
.payment-editor .payout-selection-options { margin-top: 0; gap: 16rpx; }
.recipient-manage { margin: 0; font-size: 26rpx; }
.declaration-editor .payout-selection-options { margin-top: 18rpx; gap: 16rpx; }
.payment-editor .payout-selection-option { min-height: 129rpx; }
.payment-editor .payout-selection-label,
.declaration-sources .payout-selection-label { font-weight: 500; }
.payout-selection .payout-verified { color: #367d5c; }
.payment-editor .payout-selection-icon,
.declaration-editor .payout-selection-icon { flex-basis: 72rpx; height: 72rpx; border-radius: 24rpx; }
.selection-detail {
  display: block;
  margin-top: 6rpx;
  color: #6d7180;
  font-size: 22rpx;
  font-weight: 400;
}
.payment-charges {
  display: flex;
  flex-wrap: wrap;
  gap: 2rpx 14rpx;
  line-height: 1.5;
}
.selection-caution {
  display: flex;
  align-items: center;
  box-sizing: border-box;
  padding: 16rpx 20rpx;
  border: 0;
  border-radius: 24rpx;
  background: #fff7f1;
  color: #83502c;
  font-size: 24rpx;
  line-height: 1.45;
}
.payment-caution { min-height: 118rpx; margin-top: 20rpx; }
.declaration-caution { min-height: 83rpx; }
.declaration-title { margin-top: 20rpx; }
.declaration-purposes { display: flex; flex-wrap: wrap; gap: 12rpx; margin-top: 16rpx; }
.purpose-option {
  min-width: 142rpx;
  min-height: 60rpx;
  padding: 8rpx 20rpx;
  border: 1rpx solid #e0e0ea;
  border-radius: 32rpx;
  background: #fff;
  color: #242733;
  font-size: 24rpx;
}
.purpose-option.is-selected { border-color: var(--remit-accent); background: #f0edff; color: var(--remit-accent); }
.declaration-explanation {
  box-sizing: border-box;
  width: 100%;
  min-height: 128rpx;
  height: 128rpx;
  margin-top: 16rpx;
  padding: 18rpx 20rpx;
  font-size: 26rpx;
}
.declaration-source-title { display: block; margin-top: 34rpx; font-size: 30rpx; font-weight: 700; }
.declaration-sources .payout-selection-option { min-height: 116rpx; padding-block: 16rpx; }
.payment-notice {
  margin: 12rpx 0;
  overflow-wrap: anywhere;
}
.quote-reference-value {
  display: block;
  overflow-wrap: anywhere;
}
.session-top {
  flex-shrink: 0;
  background: var(--remit-header-surface);
  border-bottom: 1rpx solid #e7e7ef;
}
.session-has-header {
  --remit-header-surface: #fff;
}
.session-figma-header {
  --remit-header-surface: var(--remit-light-surface);
}
.remit-reference-surface .session-top {
  color: #171820;
  font-weight: 700;
}
.session-figma-header .session-top { border-color: transparent; }
.profile-settings {
  position: absolute;
  inset: 0 12rpx 0 auto;
  width: 88rpx;
}
.profile-settings image {
  width: 32rpx;
  height: 32rpx;
}
.payout-selection {
  display: flex;
  flex: 1;
  flex-direction: column;
}
.payout-selection-content {
  padding: 32rpx 32rpx 0;
}
.payout-account-picker .payout-selection-content {
  padding-inline: 40rpx;
}
.bank-relationship, .bank-card-pages {
  display: flex;
  gap: 16rpx;
  margin-bottom: 24rpx;
}
.bank-relationship-option {
  flex: 1;
  min-width: 0;
  padding-inline: 4rpx;
  font-size: 28rpx;
}
.bank-relationship-option.is-selected {
  border-color: var(--remit-accent);
  color: var(--remit-accent);
}
.bank-recipient-fields {
  display: grid;
  gap: 16rpx;
  padding: 28rpx;
  color: #242733;
  font-size: 26rpx;
}
.bank-recipient-fields input {
  box-sizing: border-box;
  height: 86rpx;
  padding: 0 20rpx;
  border-radius: 16rpx;
  background: #f3f3f5;
}
.payout-selection-note {
  display: flex;
  align-items: center;
  box-sizing: border-box;
  min-height: 118rpx;
  padding: 22rpx 24rpx;
  border: 0;
  border-radius: 32rpx;
  background: #edf8f2;
  color: #367d5c;
  font-size: 24rpx;
}
.payout-section-title {
  display: block;
  margin: 30rpx 0 18rpx;
  color: #666;
  font-size: 24rpx;
}
.payout-selection-options {
  display: grid;
  gap: 20rpx;
}
.payout-selection-option {
  display: flex;
  align-items: center;
  gap: 24rpx;
  width: 100%;
  min-height: 144rpx;
  padding: 22rpx 28rpx;
  color: #242733;
  text-align: left;
  line-height: 1.4;
}
.payout-account-picker .payout-selection-option {
  padding-inline: 24rpx;
}
.payout-selection-option.is-selected {
  border-color: var(--remit-accent);
  background: #f8f7ff;
}
.payout-selection > .footer { padding-bottom: max(72rpx, env(safe-area-inset-bottom)); }
.payout-unavailable { opacity: .65; }
.payout-selection-icon {
  display: grid;
  place-items: center;
  flex: 0 0 88rpx;
  height: 88rpx;
  border-radius: 30rpx;
  background: #eeebff;
  color: var(--remit-accent);
  font-weight: 700;
}
.payout-selection-icon image {
  width: 46rpx;
  height: 46rpx;
}
.payout-selection-label {
  flex: 1;
  min-width: 0;
  font-size: 28rpx;
  font-weight: 700;
  overflow-wrap: anywhere;
}
.payout-selection-mark {
  position: relative;
  box-sizing: border-box;
  flex: 0 0 36rpx;
  height: 36rpx;
  border: 2rpx solid #b8b9c6;
  border-radius: 50%;
}
.is-selected .payout-selection-mark {
  border: 10rpx solid var(--remit-accent);
}
.reference-back {
  display: grid;
  place-items: center;
  width: 70rpx;
  height: 70rpx;
  border-radius: 50%;
  background: #eff0f4;
}
.reference-back .chevron {
  transform: rotate(180deg);
  filter: brightness(0.35);
}
.chat-navigation-title {
  display: grid;
  justify-items: center;
  gap: 2rpx;
  line-height: 1.3;
}
.chat-navigation-status {
  color: #6d7180;
  font-size: 18rpx;
}
.chat-navigation-status.is-live {
  color: #18704d;
}
.home-support {
  position: relative;
}
.home-support-unread {
  position: absolute;
  top: 2rpx;
  right: 2rpx;
  width: 14rpx;
  height: 14rpx;
  border: 3rpx solid #fff;
  border-radius: 50%;
  background: var(--remit-accent);
}
.session-quote-links {
  padding: 14rpx 0 18rpx;
}
.session-quote-links > button:only-child {
  margin-left: auto;
}
.account-content {
  flex: 1;
}
.account-content:not(.settings-content) {
  padding-top: 60rpx;
}
.account-identity,
.account-link {
  display: flex;
  align-items: center;
  gap: 22rpx;
  padding: 26rpx 32rpx;
  border: 1.5rpx solid #e6e6ee;
}
.account-identity {
  min-height: 194rpx;
}
.account-avatar,
.account-icon {
  flex-shrink: 0;
  border-radius: 24rpx;
  background: #eeebff;
}
.account-avatar {
  display: grid;
  place-items: center;
  width: 126rpx;
  height: 126rpx;
  border-radius: 50%;
  font-size: 40rpx;
}
.account-name {
  min-width: 0;
  font-size: 34rpx;
  font-weight: 700;
  overflow-wrap: anywhere;
}
.account-remittance-summary {
  display: grid;
  grid-auto-flow: column;
  grid-auto-columns: minmax(0, 1fr);
  align-content: center;
  align-items: start;
  gap: 20rpx;
  box-sizing: border-box;
  min-height: 194rpx;
  margin-top: 24rpx;
  padding: 24rpx 38rpx;
  border-radius: 38rpx;
  background: linear-gradient(150deg, #6558f2, #4e3ee4);
  color: #fff;
}
.account-summary-column {
  display: grid;
  gap: 6rpx;
  min-width: 0;
}
.account-summary-column + .account-summary-column {
  text-align: right;
}
.account-summary-label,
.account-summary-note {
  color: #ece9ff;
  font-size: 24rpx;
}
.account-summary-note {
  font-size: 18rpx;
}
.account-summary-value,
.account-summary-status {
  font-weight: 700;
  overflow-wrap: anywhere;
}
.account-summary-value {
  font-size: 46rpx;
}
.account-summary-status {
  font-size: 30rpx;
}
.account-links {
  display: grid;
  gap: 20rpx;
  margin-top: 24rpx;
}
.account-link {
  width: 100%;
  min-height: 132rpx;
  color: #242733;
  font-size: 28rpx;
  font-weight: 600;
  line-height: 1.4;
  text-align: left;
}
.account-icon {
  width: 44rpx;
  height: 44rpx;
  padding: 20rpx;
  border-radius: 30rpx;
}
.account-link-text {
  display: grid;
  gap: 4rpx;
  min-width: 0;
}
.account-link-description {
  color: #6d7180;
  font-size: 22rpx;
  font-weight: 400;
  overflow-wrap: anywhere;
}
.account-link .chevron {
  flex-shrink: 0;
  margin-left: auto;
}
.account-section-title {
  display: block;
  margin-bottom: 16rpx;
  color: #6d7180;
  font-size: 24rpx;
}
.settings-content {
  display: flex;
  flex-direction: column;
  padding-top: 64rpx;
}
.settings-content .account-section-title {
  font-weight: 600;
}
.settings-content .account-link {
  flex-shrink: 0;
  min-height: 144rpx;
  border-radius: 36rpx;
  box-shadow: 0 2rpx 4rpx rgba(31, 35, 48, 0.035);
}
.settings-content .account-link + .account-link {
  margin-top: 20rpx;
}
.legal-section-title {
  margin-top: 60rpx;
}
.settings-actions {
  display: grid;
  gap: 16rpx;
  margin-top: auto;
  padding: 48rpx 0 max(24rpx, env(safe-area-inset-bottom));
}
.account-logout {
  width: 100%;
  border: 1.5rpx solid #e6e6ee;
  border-radius: 32rpx;
  color: #b92e47;
  font-size: 28rpx;
  font-weight: 700;
}
.settings-version {
  color: #6d7180;
  font-size: 21rpx;
  text-align: center;
}
.session-bottom {
  z-index: 1;
  flex-shrink: 0;
  background: #fff;
}
.session-bottom .quote-footer {
  position: relative;
  padding-bottom: 16rpx;
  border-top: 1rpx solid #e7e7ef;
}
.quote-feedback {
  position: absolute;
  right: 0;
  bottom: 100%;
  left: 0;
  padding: 8rpx 32rpx;
  background: var(--remit-light-surface);
}
.quote-footer-action .home-savings {
  min-width: 0;
  overflow-wrap: anywhere;
}
.quote-footer-action .primary {
  flex: 1;
}
.quote-footer-action .primary[disabled] {
  opacity: 1;
}
.quote-footer-action .home-savings + .primary {
  flex: 0 0 338rpx;
}
.session-bottom .tabs {
  border-top: 1rpx solid #e7e7ef;
}
</style>
