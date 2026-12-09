<template>
  <view class="order-page">
    <RemitOrderReceipt v-if="receiptOpen && detail" :key="detail.reference" :reference="detail.reference"
      @expired="emit('expired')" @unavailable="disableReceipt" />
    <RemitRefreshScroll v-else-if="detail || detailOnly" :key="detail?.reference" :refresh="reload">
      <view class="body order-list remit-scroll-body" :class="{ 'figma-order-page': usesFigmaSurface }">
        <text v-if="error" class="description offer" role="alert">{{ error }}</text>
        <view v-if="detail" class="order-detail" :class="{ 'standard-detail': standardDetail }">
          <text v-if="detail.simulated" class="description">测试订单 · 不会扣款</text>
          <template v-if="orderStage === 'payment-review'">
            <view class="order-summary progress-hero">
              <view class="order-stage-symbol" aria-hidden="true">
                <image src="/static/remit/status-refresh.svg" mode="aspectFit" />
              </view>
              <text class="heading">{{ detail.simulated ? '模拟付款核验中' : '正在确认你的付款' }}</text>
              <text class="order-meta">{{ detail.simulated ? '此状态用于演示付款核验' : '系统正在核对本笔订单的付款信息' }}</text>
            </view>
            <view class="card order-breakdown payment-check-card">
              <view class="line"><text>订单号</text><text>{{ detail.reference }}</text></view>
              <view v-if="detail.quote" class="line">
                <text>应付金额</text><text>€{{ formatAmount(detail.quote.total_payable_minor) }}</text>
              </view>
              <view class="line"><text>下单时间</text><text>{{ formatRemitTimestamp(detail.created_at) }}</text></view>
            </view>
            <text v-if="!detail.simulated" class="progress-notice">请勿重复付款。如需核验付款凭证，可联系筷子闪汇客服。</text>
            <view v-if="!readOnly" class="order-actions progress-actions">
              <button v-if="!detail.simulated && detail.payment_url" class="primary" :disabled="busy" @tap="continuePayment">继续付款</button>
              <button class="secondary progress-home" @tap="$emit('remit')">返回首页</button>
              <button class="secondary" @tap="$emit('support', detail.reference)">联系客服</button>
            </view>
          </template>
          <template v-else-if="orderStage === 'processing'">
            <view class="order-summary is-processing">
              <text class="order-amount">{{ detail.quote ? `¥${formatAmount(detail.quote.payout_minor)}` : `€${formatAmount(detail.principal_minor)}` }}</text>
              <text class="order-status tone-progress">{{ displayStatus(detail) }}</text>
              <text class="order-meta">{{ detail.quote ? '报价到账金额' : '汇款本金' }}</text>
            </view>
            <view class="card order-progress" aria-label="汇款进度">
                <view v-for="(step, index) in processingSteps" :key="step" class="order-progress-step" :class="{ 'is-current': index === 2 }">
                <view class="order-progress-mark" :class="{ 'is-done': index < 2 }" aria-hidden="true" />
                <view>
                  <text class="block">{{ step }}</text>
                  <text v-if="index === 0" class="order-meta">{{ formatRemitTimestamp(detail.created_at, 'time') }}</text>
                  <text v-else-if="index === 1" class="order-meta">{{ detail.simulated ? '模拟核验已完成' : '付款已确认' }}</text>
                  <text v-else-if="index === 2" class="order-meta">正在处理</text>
                  <text v-else-if="index === 3" class="order-meta">等待处理</text>
                </view>
              </view>
            </view>
            <view v-if="!readOnly" class="line card progress-help">
              <image class="progress-help-icon" src="/static/remit/support.svg" mode="aspectFit" aria-hidden="true" />
              <view class="progress-help-copy">
                <text class="block">需要帮助？</text>
                <text class="order-meta">客服可协助查询本笔汇款</text>
              </view>
              <button class="inline-action accent" @tap="$emit('support', detail.reference)">客服 ›</button>
            </view>
          </template>
          <template v-else-if="showingSentResult">
            <view class="order-summary progress-hero sent-hero">
              <view class="order-stage-symbol is-sent" aria-hidden="true"><view class="refund-tick" /></view>
              <text class="order-amount">{{ detail.quote ? `¥${formatAmount(detail.quote.payout_minor)}` : `€${formatAmount(detail.principal_minor)}` }}</text>
              <text class="order-meta">{{ detail.quote ? '报价到账金额' : '汇款本金' }}</text>
            </view>
            <text class="order-status tone-success sent-status">{{ displayStatus(detail) }}</text>
            <view class="card order-breakdown sent-breakdown">
              <view v-if="detail.provider_checked_at" class="line">
                <text>状态更新时间</text>
                <text>{{ formatRemitTimestamp(detail.provider_checked_at) }}</text>
              </view>
              <view class="line"><text>汇款本金</text><text>€{{ formatAmount(detail.principal_minor) }}</text></view>
              <template v-if="detail.quote">
                <view v-if="detail.quote.base_fee_minor !== undefined" class="line"><text>汇款手续费</text><text>€{{ formatAmount(detail.quote.base_fee_minor) }}</text></view>
                <view class="line"><text>报价汇率</text><text>1 EUR = {{ (detail.quote.rate_ten_thousandths / 10000).toFixed(4) }} CNY</text></view>
                <view class="line"><text>合计支付</text><text>€{{ formatAmount(detail.quote.total_payable_minor) }}</text></view>
              </template>
            </view>
            <text class="progress-notice sent-notice">
              {{ detail.simulated ? '模拟下发完成，收款账户不会收到资金。' : '汇款已下发，实际到账请以收款账户记录为准。' }}
            </text>
            <view class="order-actions progress-actions">
              <button v-if="!readOnly" class="primary" @tap="$emit('remit')">再次汇款</button>
              <button v-if="canViewReceipt" class="secondary" :disabled="busy" @tap="receiptOpen = true">查看电子回单</button>
              <button v-else class="secondary" @tap="showSentResult = false">查看订单详情</button>
            </view>
          </template>
          <template v-else>
            <view v-if="refundStatus" class="refund-summary">
              <view class="refund-symbol" :class="{ completed: refundStatus === 'complete' }" aria-hidden="true">
                <view v-if="refundStatus === 'complete'" class="refund-tick" />
                <image v-else src="/static/remit/status-refund.svg" mode="aspectFit" />
              </view>
              <text v-if="refundStatus === 'complete'" class="order-status tone-success">{{ detail.simulated ? '模拟退款完成' : '退款完成' }}</text>
              <text class="refund-title">{{ displayStatus(detail) }}</text>
            </view>
            <view v-else class="order-summary">
              <text class="order-status" :class="statusTone(detail)">{{ displayStatus(detail) }}</text>
              <text class="order-amount">
                {{ detail.quote ? `¥${formatAmount(detail.quote.payout_minor)}` : `€${formatAmount(detail.principal_minor)}` }}
              </text>
              <text class="order-meta">{{ detail.quote ? '报价到账金额' : '汇款本金' }}</text>
            </view>
            <view v-if="sepaTransfer" class="card order-breakdown sepa-instructions">
              <text class="sepa-title">SEPA 转账信息</text>
              <view class="line"><text>应付金额</text><text>€{{ formatAmount(sepaTransfer.amount_minor) }}</text></view>
              <view class="line"><text>收款户名</text><text>{{ sepaTransfer.beneficiary }}</text></view>
              <view class="sepa-field">
                <view class="line">
                  <text>IBAN</text>
                  <button class="inline-action accent" aria-label="复制 IBAN" @tap="copyTransferField(sepaTransfer.iban)">复制</button>
                </view>
                <text class="sepa-value">{{ sepaTransfer.iban.match(/.{1,4}/g)?.join(' ') }}</text>
              </view>
              <view v-if="sepaTransfer.reference" class="sepa-field">
                <view class="line">
                  <text>付款附言</text>
                  <button class="inline-action accent" aria-label="复制付款附言" @tap="copyTransferField(sepaTransfer.reference)">复制</button>
                </view>
                <text class="sepa-value">{{ sepaTransfer.reference }}</text>
              </view>
            </view>
            <view v-if="refundStatus" class="card order-breakdown">
              <view class="line"><text>原订单号</text><text>{{ detail.reference }}</text></view>
              <view v-if="detail.refund_details?.refund_amount_minor != null" class="line">
                <text>退款金额</text><text>€{{ formatAmount(detail.refund_details.refund_amount_minor) }}</text>
              </view>
              <view v-if="detail.refund_details?.refund_completed_at" class="line">
                <text>退款完成时间</text><text>{{ formatRemitTimestamp(detail.refund_details.refund_completed_at) }}</text>
              </view>
              <view v-if="detail.refund_details?.refund_reference" class="line">
                <text>退款追踪号</text><text class="sepa-value">{{ detail.refund_details.refund_reference }}</text>
              </view>
              <view class="line"><text>下单时间</text><text>{{ formatRemitTimestamp(detail.created_at) }}</text></view>
              <view v-if="detail.provider_checked_at" class="line">
                <text>状态更新时间</text><text>{{ formatRemitTimestamp(detail.provider_checked_at) }}</text>
              </view>
            </view>
            <text v-if="refundStatus" class="progress-notice refund-notice" :class="{ 'is-complete': refundStatus === 'complete' }">
              {{ refundNotice }}
            </text>
            <button v-if="refundStatus && detail.quote" class="inline-action accent" @tap="showOriginalQuote = !showOriginalQuote">
              {{ showOriginalQuote ? '收起原订单费用' : '查看原订单费用' }}
            </button>
            <view v-if="!refundStatus || (showOriginalQuote && detail.quote)" class="card order-breakdown">
              <template v-if="!refundStatus">
                <view class="line"><text>订单编号</text><text>{{ detail.reference }}</text></view>
                <view class="line"><text>下单时间</text><text>{{ formatRemitTimestamp(detail.created_at) }}</text></view>
              </template>
              <view class="line"><text>汇款本金</text><text>€{{ formatAmount(detail.principal_minor) }}</text></view>
              <template v-if="detail.quote">
                <view class="line">
                  <text>报价汇率</text>
                  <text>1 EUR = {{ (detail.quote.rate_ten_thousandths / 10000).toFixed(4) }} CNY</text>
                </view>
                <view v-if="detail.quote.base_fee_minor !== undefined" class="line"><text>汇款手续费</text><text>€{{ formatAmount(detail.quote.base_fee_minor) }}</text></view>
                <view v-if="detail.quote.discount_minor" class="line"><text>优惠减免</text><text>−€{{ formatAmount(detail.quote.discount_minor) }}</text></view>
                <view v-if="detail.quote.channel_fee_minor !== undefined" class="line"><text>付款通道费</text><text>€{{ formatAmount(detail.quote.channel_fee_minor) }}</text></view>
                <view class="line order-total"><text>合计支付</text><text>€{{ formatAmount(detail.quote.total_payable_minor) }}</text></view>
              </template>
            </view>
            <text v-if="!refundStatus && detail.provider_checked_at" class="description">
              状态更新时间 {{ formatRemitTimestamp(detail.provider_checked_at) }}
            </text>
            <view class="order-actions">
              <button v-if="!readOnly && !detail.simulated && detail.payment_url" class="primary" :disabled="busy" @tap="continuePayment">继续付款</button>
              <button v-if="orderStage === 'sent'" class="inline-action accent" :disabled="busy" @tap="showSentResult = !showSentResult">
                查看汇款结果
              </button>
              <button v-if="canViewReceipt" class="secondary" :disabled="busy" @tap="receiptOpen = true">查看电子回单</button>
              <view v-if="!readOnly" class="line order-action-pair">
                <button class="secondary" @tap="$emit('support', detail.reference)">联系筷子闪汇客服</button>
                <button v-if="!refundStatus && detail.status_label === '已下发'" class="primary" :disabled="busy" @tap="$emit('remit')">
                  再次汇款
                </button>
              </view>
            </view>
          </template>
          <view v-if="paymentLabel(detail) || payoutLabel(detail)" class="card order-breakdown">
            <view v-if="paymentLabel(detail)" class="line"><text>付款方式</text><text>{{ paymentLabel(detail) }}</text></view>
            <view v-if="payoutLabel(detail)" class="line"><text>到账方式</text><text>{{ payoutLabel(detail) }}</text></view>
            <view v-if="detail.simulation_recipient_label" class="line"><text>模拟收款人</text><text>{{ detail.simulation_recipient_label }}</text></view>
            <view v-if="detail.provider_rates?.payee_exchange_rate" class="line">
              <text>渠道返回的收款汇率</text><text>1 EUR = {{ detail.provider_rates.payee_exchange_rate }} CNY</text>
            </view>
          </view>
          <view v-if="!readOnly && detail.material_reference" class="order-actions">
            <button class="primary" :disabled="busy" @tap="$emit('material', detail.material_reference)">补充资料</button>
          </view>
          <button v-if="!readOnly && detail.can_simulate" class="secondary" role="button" tabindex="0"
            :disabled="busy" @tap="openSimulationChoice">
            选择模拟状态
          </button>
        </view>
      </view>
    </RemitRefreshScroll>
    <ChoiceSheet
      v-if="simulationOrder && simulationOrder === detail?.reference && detail.can_simulate && !readOnly"
      title="选择模拟状态"
      :options="simulationSteps"
      @select="simulateOrder"
      @close="closeSimulationChoice"
    />

    <RemitRefreshScroll v-if="!detailOnly" v-show="!detail" :refresh="reload">
      <view class="body order-list remit-scroll-body">
        <view class="order-filters" role="group" aria-label="订单状态筛选">
          <button
            v-for="filter in filters" :key="filter.value" class="order-filter"
            :class="{ 'is-selected': selectedFilter === filter.value }"
            :aria-pressed="selectedFilter === filter.value" :disabled="busy" @tap="selectFilter(filter.value)"
          >{{ filter.label }}</button>
        </view>
        <text v-if="error" class="description offer" role="alert">{{ error }}</text>
        <RemitEmptyState v-else-if="hasLoaded && !busy && !items.length"
          :title="selectedFilter === 'all' ? '暂无汇款订单' : '暂无该状态的汇款订单'" />
        <button
          v-for="order in items" :key="order.reference" class="card order-card"
          :disabled="busy" @tap="open(order.reference)"
        >
          <view class="line order-card-top">
            <text class="order-status" :class="statusTone(order)">{{ displayStatus(order) }}</text>
            <text class="order-meta">{{ formatRemitTimestamp(order.created_at) }}</text>
          </view>
          <view class="line order-card-value">
            <view>
              <text v-if="payoutLabel(order)" class="block order-card-label">{{ payoutLabel(order) }}</text>
              <text :class="payoutLabel(order) ? 'order-meta' : 'order-card-label'">
                {{ order.quote && !isRefund(order) ? '报价到账金额' : '汇款本金' }}
              </text>
            </view>
            <view class="order-card-amounts">
              <template v-if="order.quote && !isRefund(order)">
                <text class="order-amount">¥{{ formatAmount(order.quote.payout_minor) }}</text>
                <text class="order-meta">€{{ formatAmount(order.principal_minor) }}</text>
              </template>
              <text v-else class="order-amount">€{{ formatAmount(order.principal_minor) }}</text>
            </view>
          </view>
          <view class="line order-card-reference">
            <text class="order-meta">订单编号 {{ order.reference }}</text>
            <image class="chevron" src="/static/remit/chevron.svg" mode="aspectFit" />
          </view>
        </button>
        <view v-if="pages > 1" class="line">
          <button class="inline-action" :disabled="busy || page <= 1" @tap="load(page - 1)">上一页</button>
          <text>{{ page }} / {{ pages }}</text>
          <button class="inline-action" :disabled="busy || page >= pages" @tap="load(page + 1)">下一页</button>
        </view>
      </view>
    </RemitRefreshScroll>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import RemitEmptyState from './RemitEmptyState.vue';
import ChoiceSheet from '@/components/choice-sheet/ChoiceSheet.vue';
import RemitRefreshScroll from './RemitRefreshScroll.vue';
import RemitOrderReceipt from './RemitOrderReceipt.vue';
import { useRemitLoading } from './useRemitLoading';
import request, { UnauthorizedError } from '@/request/http';
import { getErrorMessage } from '@/shared/utils/error';
import { formatAmount, formatRemitTimestamp } from './previewOrder';

interface Order {
  reference: string;
  principal_minor: number;
  status_label: string;
  simulated?: boolean;
  can_simulate?: boolean;
  provider_checked_at: string | null;
  created_at: string;
  quote?: {
    payout_minor: number;
    rate_ten_thousandths: number;
    total_payable_minor: number;
    base_fee_minor?: number;
    discount_minor?: number;
    channel_fee_minor?: number;
  };
  payment_url?: string | null;
  sepa_transfer?: { beneficiary: string; iban: string; reference?: string; amount_minor: number } | null;
  payment_method?: string | null;
  payout_method?: string | null;
  simulation_recipient_label?: string;
  provider_rates?: { payee_exchange_rate?: string };
  material_reference?: string | null;
  can_refresh?: boolean;
  can_view_receipt?: boolean;
  income_code?: string;
  outgoing_code?: string;
  refund_code?: string;
  refund_details?: { refund_amount_minor?: number; refund_completed_at?: string; refund_reference?: string };
}

function paymentLabel(order: Order): string | undefined {
  switch (order.payment_method) {
    case 'sepa': return 'SEPA 银行转账';
    case 'applePay': return 'Apple Pay';
    case 'ideal': return 'iDEAL';
    case 'card': return '借记卡 / 信用卡';
  }
}

function payoutLabel(order: Order): string | undefined {
  if (order.payout_method === 'bank') return '银行卡收款';
  if (order.payout_method === 'wechat') return '微信收款';
}

function displayStatus(order: Order): string {
  return order.simulated ? `模拟 · ${order.status_label}` : order.status_label;
}

const emit = defineEmits<{
  expired: [];
  detail: [open: boolean];
  support: [reference: string];
  material: [reference: string];
  remit: [];
}>();
const props = withDefaults(defineProps<{
  initialOrder?: string;
  detailOnly?: boolean;
  pageVisible?: boolean;
  readOnly?: boolean;
}>(), { pageVisible: true });
const path = 'app/remittance/orders';
const options = { handleUnauthorized: false };
const simulationSteps = [
  { label: '付款核验中', value: 'review' },
  { label: '汇款处理中', value: 'paid' },
  { label: '汇款结果', value: 'delivered' },
  { label: '需要补充资料', value: 'materials' },
  { label: '退款处理中', value: 'refunding' },
  { label: '退款完成', value: 'refunded' },
] as const;
const filters = [
  { value: 'all', label: '全部' },
  { value: 'processing', label: '处理中' },
  { value: 'completed', label: '已完成' },
  { value: 'refund', label: '退款' },
] as const;
type OrderFilter = (typeof filters)[number]['value'];
const selectedFilter = ref<OrderFilter>('all');
const items = ref<Order[]>([]);
const detail = ref<Order>();
const receiptOpen = ref(false);
const canViewReceipt = computed(() => !props.readOnly && detail.value?.can_view_receipt === true);
const sepaTransfer = computed(() => {
  const order = detail.value;
  const transfer = order?.sepa_transfer;
  if (!order || props.readOnly || order.simulated || order.payment_method !== 'sepa'
    || (order.income_code !== '02' && order.income_code !== '03') || order.refund_code !== '00') {
    return undefined;
  }
  if (!transfer || typeof transfer.beneficiary !== 'string' || !transfer.beneficiary.trim()
    || typeof transfer.iban !== 'string' || !/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/.test(transfer.iban)
    || !Number.isSafeInteger(transfer.amount_minor) || transfer.amount_minor <= 0) {
    return undefined;
  }
  return transfer;
});
const simulationOrder = ref<string>();
const detailOpen = computed(() => Boolean(detail.value));
const showOriginalQuote = ref(false);
const showSentResult = ref(Boolean(props.initialOrder) && !props.detailOnly);
const refundStatus = computed(() => {
  const order = detail.value;
  if (!order || !isRefund(order)) return undefined;
  return order.refund_code === '04' ? 'complete' : 'other';
});
const orderStage = computed(() => {
  const order = detail.value;
  if (!order || isRefund(order)) return undefined;
  if (order.status_label === '已下发') return 'sent';
  if (order.status_label === '已付款，汇款处理中') return 'processing';
  if (order.status_label === '付款审核中') return 'payment-review';
  return undefined;
});
const showingSentResult = computed(() => orderStage.value === 'sent' && showSentResult.value && !receiptOpen.value);

function disableReceipt() {
  if (detail.value) detail.value.can_view_receipt = false;
}

function copyTransferField(data: string) {
  uni.setClipboardData({
    data,
    fail: () => uni.showToast({ title: '暂时无法复制，请手动输入', icon: 'none' }),
  });
}
const usesFigmaSurface = computed(() => showingSentResult.value || orderStage.value === 'processing' || orderStage.value === 'payment-review');
const hasWhiteHeader = computed(() => showingSentResult.value || orderStage.value === 'processing');
const standardDetail = computed(() =>
  !refundStatus.value && !showingSentResult.value && orderStage.value !== 'processing' && orderStage.value !== 'payment-review',
);
const detailTitle = computed(() => {
  if (receiptOpen.value) return '电子回单';
  if (detail.value?.simulated && refundStatus.value) return '模拟退款';
  if (detail.value?.simulated && showingSentResult.value) return '模拟汇款结果';
  if (refundStatus.value === 'complete') return '处理结果';
  if (refundStatus.value) return '退款进度';
  if (showingSentResult.value) return '汇款结果';
  if (orderStage.value === 'processing' || orderStage.value === 'payment-review') return '订单进度';
  return '订单详情';
});
const refundNotice = computed(() => {
  if (detail.value?.simulated) {
    return '此订单仅用于演示退款状态，付款账户不会收到退款。';
  }
  return refundStatus.value === 'complete'
    ? '可在原付款账户的明细中核对退款。'
    : '退款进度以订单状态为准。如需帮助，可咨询筷子闪汇客服。';
});
const processingSteps = computed(() => detail.value?.simulated
  ? ['测试订单已创建', '模拟付款核验', '模拟汇款处理中', '模拟下发', '模拟到账']
  : ['订单已创建', '已确认收到付款', '汇款处理中', '人民币下发', '到账确认']);
const error = ref('');
const busy = ref(false);
const foregroundBusy = ref(false);
const hasLoaded = ref(false);
useRemitLoading(() => foregroundBusy.value && props.pageVisible);
const page = ref(1);
const pages = ref(0);
let active = true;
let awaitingReturn = false;
let returnQueued = false;
let poll: ReturnType<typeof setTimeout> | undefined;
let remainingPolls = 0;
let initialOrderLoaded: Promise<boolean> | undefined;

async function fetchOrder(reference: string, queryProvider: boolean): Promise<Order> {
  return queryProvider
    ? request.post<Order>(`${path}/${reference}/refresh`, {}, options)
    : request.get<Order>(`${path}/${reference}`, {}, options);
}

function unsettled(order: Order): boolean {
  return order.can_refresh === true && order.refund_code !== '04'
    && !(order.income_code === '00' && order.outgoing_code === '05' && order.refund_code === '00')
    && !(['05', '06', '07', '08'].includes(order.income_code ?? '') && order.refund_code === '00');
}

function returned() {
  if (!awaitingReturn || !canAutoRefresh()) return;
  if (busy.value) {
    returnQueued = true;
    return;
  }
  returnQueued = false;
  awaitingReturn = false;
  remainingPolls = 2;
  void refreshDetail(true);
}

function canAutoRefresh(): boolean {
  let visible = props.pageVisible;
  // #ifdef H5
  visible = visible && document.visibilityState === 'visible';
  // #endif
  return active && visible && !props.readOnly;
}

async function refreshDetail(automatic = false, showLoading = !automatic) {
  const reference = detail.value?.reference;
  if (!reference) return false;
  clearTimeout(poll);
  let succeeded = false;
  await run(async () => {
    const fresh = await fetchOrder(reference, detail.value?.can_refresh === true);
    if (!active || detail.value?.reference !== reference) return;
    detail.value = fresh;
    succeeded = true;
  }, showLoading);
  if (automatic && succeeded && canAutoRefresh() && detail.value && unsettled(detail.value) && remainingPolls > 0) {
    remainingPolls -= 1;
    poll = setTimeout(() => { void refreshDetail(true); }, 12000);
  }
  return succeeded;
}

function statusTone(order: Order) {
  if (order.status_label === '已下发') return 'tone-success';
  if (/退款|异常|未完成/.test(order.status_label)) return 'tone-warning';
  return 'tone-progress';
}

function isRefund(order: Order): boolean {
  return ['01', '02', '03', '04', '05', '06', '07'].includes(order.refund_code ?? '');
}

async function run(action: () => Promise<void>, showLoading = true) {
  if (!active || busy.value) return;
  busy.value = true;
  error.value = '';
  foregroundBusy.value = showLoading;
  try {
    await action();
  } catch (reason) {
    if (!active) return;
    if (reason instanceof UnauthorizedError && active) emit('expired');
    else error.value = getErrorMessage(reason, '读取订单失败，请稍后重试');
  } finally {
    foregroundBusy.value = false;
    busy.value = false;
    if (returnQueued && canAutoRefresh()) returned();
  }
}

function load(next: number, showLoading = true) {
  const filter = selectedFilter.value;
  const params = filter === 'all' ? { page: next } : { page: next, status: filter };
  return run(async () => {
    const result = await request.get<{ list: Order[]; page: number; total_pages: number; status_filter?: string }>(path, params, options);
    if (!active) return;
    if (filter !== 'all' && result.status_filter !== filter) throw new Error('当前服务暂不支持订单状态筛选');
    items.value = result.list;
    hasLoaded.value = true;
    page.value = result.page;
    pages.value = result.total_pages;
  }, showLoading);
}

function selectFilter(filter: OrderFilter) {
  if (busy.value || selectedFilter.value === filter) return;
  selectedFilter.value = filter;
  items.value = [];
  page.value = 1;
  pages.value = 0;
  void load(1);
}

function open(reference: string, showLoading = true) {
  return run(async () => {
    const order = await request.get<Order>(path + '/' + reference, {}, options);
    if (active) {
      detail.value = order;
      emit('detail', true);
    }
  }, showLoading);
}

async function loadInitialOrder(reference: string) {
  await open(reference);
  if (!active || detail.value?.reference !== reference) return false;
  // H5 预开的付款标签页可能已取得焦点，仍需先核对本笔订单。
  if (!props.readOnly && props.pageVisible && detail.value.can_refresh) return refreshDetail();
  return true;
}

function openPaymentPage(order: Order, paymentWindow: Window | null): boolean {
  const url = order.payment_url;
  if (order.simulated || !url || !/^https:\/\//.test(url)) return false;
  // #ifdef H5
  if (!paymentWindow || paymentWindow.closed) return false;
  paymentWindow.location.replace(url);
  // #endif
  awaitingReturn = true;
  // #ifdef APP-PLUS
  plus.runtime.openURL(url, () => {
    awaitingReturn = false;
    error.value = '无法打开付款页面';
  });
  // #endif
  return true;
}

async function openInitialPayment(reference: string, paymentWindow: Window | null) {
  if (!await initialOrderLoaded || !active || props.readOnly || !props.pageVisible) return false;
  const order = detail.value;
  return order?.reference === reference && openPaymentPage(order, paymentWindow);
}

function continuePayment() {
  const order = detail.value;
  if (!order || order.simulated || busy.value) return;
  let paymentWindow: Window | null = null;
  // H5 需要在点击时打开窗口，避免异步查询结束后被浏览器拦截。
  // #ifdef H5
  paymentWindow = window.open('about:blank', '_blank');
  if (!paymentWindow) {
    error.value = '请允许浏览器打开付款页面';
    return;
  }
  paymentWindow.opener = null;
  // #endif
  void run(async () => {
    let opened = false;
    try {
      const fresh = await fetchOrder(order.reference, order.can_refresh === true);
      if (!active || detail.value?.reference !== order.reference) return;
      detail.value = fresh;
      opened = openPaymentPage(fresh, paymentWindow);
      if (!opened) {
        throw new Error('付款链接已不可用，请查看最新订单状态');
      }
    } finally {
      // #ifdef H5
      if (!opened) paymentWindow?.close();
      // #endif
    }
  });
}

function openSimulationChoice() {
  const order = detail.value;
  if (!order?.can_simulate || props.readOnly || busy.value) return;
  simulationOrder.value = order.reference;
}

function closeSimulationChoice(): boolean {
  if (!simulationOrder.value) return false;
  simulationOrder.value = undefined;
  return true;
}

function simulateOrder(value: string) {
  const order = detail.value;
  if (!order?.can_simulate || order.reference !== simulationOrder.value || props.readOnly || busy.value) return;
  const step = simulationSteps.find(option => option.value === value);
  if (!step) return;
  closeSimulationChoice();
  void run(async () => {
    const next = await request.post<Order>(`${path}/${order.reference}/refresh`, { simulation_step: step.value }, options);
    if (!active || detail.value?.reference !== order.reference) return;
    detail.value = next;
    showSentResult.value = step.value === 'delivered';
  });
}

function back(): boolean {
  if (receiptOpen.value) {
    receiptOpen.value = false;
    return true;
  }
  if (busy.value) return true;
  if (!detail.value) return false;
  detail.value = undefined;
  showOriginalQuote.value = false;
  showSentResult.value = false;
  clearTimeout(poll);
  awaitingReturn = false;
  returnQueued = false;
  error.value = '';
  emit('detail', false);
  if (!items.value.length) void load(1);
  return true;
}

async function reload() {
  const reference = detail.value?.reference ?? (props.detailOnly ? props.initialOrder : undefined);
  if (detail.value && !props.readOnly) {
    await refreshDetail(false, false);
    return;
  }
  return reference ? open(reference, false) : load(page.value, false);
}

function refreshStoredDetail() {
  const reference = detail.value?.reference;
  if (reference) return open(reference, false);
}

watch(() => props.pageVisible, (visible) => {
  if (visible) returned();
  else clearTimeout(poll);
});
// #ifdef H5
function visibilityChanged() {
  if (document.visibilityState === 'visible') returned();
  else clearTimeout(poll);
}
// #endif
onMounted(async () => {
  // #ifdef H5
  document.addEventListener('visibilitychange', visibilityChanged);
  // #endif
  if (props.initialOrder) {
    initialOrderLoaded = loadInitialOrder(props.initialOrder);
    await initialOrderLoaded;
  } else {
    await load(1);
  }
});
onUnmounted(() => {
  active = false;
  returnQueued = false;
  awaitingReturn = false;
  clearTimeout(poll);
  // #ifdef H5
  document.removeEventListener('visibilitychange', visibilityChanged);
  // #endif
});
defineExpose({ back, closeSimulationChoice, detailOpen, detailTitle, usesFigmaSurface, hasWhiteHeader, showingSentResult, refreshStoredDetail, openInitialPayment });
</script>

<style scoped>
.order-page,
.order-list {
  display: flex;
  flex: 1;
  min-height: 0;
  flex-direction: column;
}
.order-page {
  overflow: hidden;
}
.order-list {
  gap: 26rpx;
  padding-bottom: 20rpx;
}
.order-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 16rpx;
  margin: 20rpx 0 8rpx;
}
.order-filter {
  box-sizing: border-box;
  min-height: 80rpx;
  padding: 0 24rpx;
  border: 2rpx solid #e7e7ef;
  border-radius: 99rpx;
  background: #fff;
  color: #303030;
  font-size: 24rpx;
  font-weight: 600;
  line-height: 76rpx;
}
.order-filter.is-selected {
  border-color: var(--remit-accent);
  background: #eeebff;
  color: var(--remit-accent);
}
.order-filter[disabled] {
  opacity: 0.72;
}
.figma-order-page { padding: 24rpx 32rpx calc(70rpx + env(safe-area-inset-bottom)); }
.order-card {
  display: grid;
  gap: 18rpx;
  width: 100%;
  padding: 32rpx;
  color: #111318;
  text-align: left;
  line-height: 1.45;
}
.order-card-top { align-items: flex-start; }
.order-card-value { align-items: flex-start; min-height: 78rpx; }
.order-card-label { font-weight: 700; }
.order-card-amounts {
  display: grid;
  justify-items: end;
  gap: 2rpx;
  min-width: 0;
}
.order-card-reference { padding-top: 16rpx; border-top: 1rpx solid #e7e7ef; }
.order-card-reference .chevron { flex-shrink: 0; }
.order-meta { color: #6d7180; font-size: 24rpx; overflow-wrap: anywhere; min-width: 0; }
.order-amount { font-size: 40rpx; font-weight: 700; overflow-wrap: anywhere; }
.order-status { padding: 6rpx 14rpx; border-radius: 99rpx; font-size: 22rpx; line-height: 1.4; }
.tone-success { color: #0a7451; background: #e7f7ef; }
.tone-warning { color: #a94722; background: #fff0e6; }
.tone-progress { color: #5243cb; background: #eeebff; }
.order-detail { display: flex; flex: 1; flex-direction: column; gap: 24rpx; }
.order-summary { display: grid; justify-items: center; gap: 14rpx; padding: 10rpx 0; }
.order-summary .order-amount { font-size: 54rpx; }
.order-summary.is-processing {
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  justify-items: start;
  gap: 4rpx 16rpx;
  padding-bottom: 0;
}
.order-summary.is-processing .order-meta { grid-column: 1 / -1; }
.order-summary.is-processing .order-amount { font-size: 46rpx; }
.progress-hero { gap: 16rpx; padding-top: 44rpx; text-align: center; }
.progress-hero .order-stage-symbol { margin: 0 0 22rpx; }
.progress-hero .heading { font-size: 42rpx; }
.sent-hero { gap: 14rpx; }
.sent-hero .order-amount { font-size: 48rpx; }
.order-stage-symbol {
  display: grid;
  place-items: center;
  width: 240rpx;
  height: 240rpx;
  margin: 30rpx 0 20rpx;
  border-radius: 78rpx;
  background: #ece9ff;
}
.order-stage-symbol image { width: 110rpx; height: 110rpx; }
.order-stage-symbol.is-sent { background: #edf8f2; }
.order-stage-symbol.is-sent .refund-tick {
  width: 31rpx;
  height: 67rpx;
  border-color: #303030;
  border-width: 0 4rpx 4rpx 0;
  border-radius: 0;
}
.payment-check-card { background: #f0eff1; }
.payment-check-card .line > :last-child { font-weight: 500; }
.progress-notice {
  display: block;
  padding: 24rpx;
  border-radius: 24rpx;
  background: #ededed;
  color: #666;
  font-size: 24rpx;
  line-height: 1.5;
}
.progress-notice.sent-notice { color: #367d5c; background: #edf8f2; }
.sent-status { align-self: flex-start; margin: -8rpx 0 -5rpx; }
.order-breakdown.sent-breakdown { gap: 24rpx; }
.progress-actions .progress-home {
  background: #eeebff;
  border-color: transparent;
  color: var(--remit-accent);
}
.order-progress {
  display: grid;
  gap: 0;
  padding: 32rpx;
}
.order-progress-step:last-child { min-height: 60rpx; }
.order-progress-step {
  position: relative;
  display: grid;
  grid-template-columns: 36rpx minmax(0, 1fr);
  align-items: start;
  gap: 28rpx;
  min-height: 130rpx;
  padding-top: 8rpx;
  box-sizing: border-box;
  font-size: 28rpx;
  font-weight: 600;
}
.order-progress-step .order-meta { display: block; margin-top: 12rpx; font-weight: 400; }
.order-progress-step:not(:last-child)::before {
  position: absolute;
  top: 28rpx;
  bottom: -28rpx;
  left: 17rpx;
  width: 2rpx;
  background: #e2e2ea;
  content: "";
}
.order-progress-mark {
  z-index: 1;
  box-sizing: border-box;
  width: 36rpx;
  height: 36rpx;
  border: 4rpx solid #e2e2ea;
  border-radius: 50%;
  background: #fff;
}
.order-progress-mark.is-done { border: 12rpx solid #5eaa80; }
.order-progress-step.is-current .order-progress-mark { border: 12rpx solid var(--remit-accent); }
.progress-help { justify-content: flex-start; padding: 16rpx 20rpx; background: #ededed; }
.progress-help-copy { flex: 1; min-width: 0; }
.progress-help-icon {
  flex: 0 0 76rpx;
  width: 76rpx;
  height: 76rpx;
}
.order-breakdown { display: grid; gap: 20rpx; padding: 32rpx; color: #6d7180; font-size: 24rpx; }
.sepa-title { color: #303030; font-size: 30rpx; font-weight: 700; }
.sepa-field { display: grid; gap: 8rpx; }
.sepa-field .line { min-height: 44rpx; }
.sepa-instructions .sepa-field .line button { font-size: 24rpx; }
.sepa-value { color: #303030; font-size: 28rpx; overflow-wrap: anywhere; }
.order-breakdown .line > :first-child { flex-shrink: 0; }
.order-breakdown .line > :last-child {
  min-width: 0;
  color: #111318;
  font-size: 28rpx;
  font-weight: 700;
  text-align: right;
  overflow-wrap: anywhere;
}
.order-total { padding-top: 18rpx; border-top: 1rpx solid #e7e7ef; }
.standard-detail .order-breakdown {
  gap: 30rpx;
  padding: 30rpx 32rpx;
  border-color: #e9e9f0;
  border-radius: 36rpx;
  box-shadow: 0 2rpx 5rpx rgba(31, 35, 48, 0.035);
}
.standard-detail .order-breakdown .line > :last-child { font-size: 34rpx; line-height: 1.24; }
.standard-detail .order-action-pair .primary { box-shadow: 0 10rpx 24rpx rgba(78, 61, 219, 0.21); }
.refund-summary {
  display: grid;
  justify-items: center;
  gap: 20rpx;
  padding: 44rpx 0 24rpx;
  text-align: center;
}
.refund-symbol {
  display: grid;
  place-items: center;
  width: 258rpx;
  height: 258rpx;
  margin-bottom: 42rpx;
  border-radius: 90rpx;
  background: #eeebff;
}
.refund-symbol image { width: 112rpx; height: 112rpx; }
.refund-symbol.completed { background: #e7f7ef; }
.refund-notice { color: #367d5c; background: #edf8f2; }
.refund-notice.is-complete { color: #83502c; background: #fff2e9; }
.refund-tick {
  width: 36rpx;
  height: 80rpx;
  border: solid #111318;
  border-width: 0 11rpx 11rpx 0;
  border-radius: 8rpx;
  transform: translateY(-14rpx) rotate(40deg);
}
.refund-title { color: #111318; font-size: 42rpx; font-weight: 700; }
.order-actions {
  display: grid;
  gap: 14rpx;
  margin-top: auto;
  padding-top: 28rpx;
  padding-bottom: env(safe-area-inset-bottom);
}
.progress-actions {
  gap: 18rpx;
  padding-bottom: calc(4rpx + env(safe-area-inset-bottom));
}
.order-action-pair .primary,
.order-action-pair .secondary {
  flex: 1;
  min-width: 0;
  border-radius: 32rpx;
  font-size: 26rpx;
  font-weight: 700;
}
</style>
