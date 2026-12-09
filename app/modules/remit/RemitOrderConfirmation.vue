<template>
  <view class="order-confirmation">
    <view class="body confirmation-content">
      <view class="card confirmation-card confirmation-quote-card">
        <text class="confirmation-caption">汇款</text>
        <view class="confirmation-amounts">
          <text class="confirmation-money">€{{ formatAmount(quote.principal_minor) }}</text>
          <text class="confirmation-arrow" aria-hidden="true">→</text>
          <text class="confirmation-money confirmation-receiving accent" :aria-label="'报价到账金额 ' + formatAmount(quote.payout_minor) + ' 人民币'">
            ¥{{ formatAmount(quote.payout_minor) }}
          </text>
        </view>
        <view class="line confirmation-rate">
          <text>报价汇率 {{ (quote.rate_ten_thousandths / 10000).toFixed(4) }}</text>
          <text>{{ quote.eta }}</text>
        </view>
      </view>

      <view class="line card confirmation-account-row">
        <view class="confirmation-row-icon" aria-hidden="true">
          <text v-if="quote.payout_method === 'wechat'">微</text>
          <image v-else src="/static/remit/bank-card.svg" mode="aspectFit" />
        </view>
        <view class="confirmation-row-content">
          <text class="confirmation-account">到账：{{ accountLabel }}</text>
          <text class="confirmation-caption">{{ accountStatus }}</text>
        </view>
        <button class="inline-action accent" :disabled="busy || expired" @tap="$emit('account')">更换</button>
      </view>
      <view class="line card confirmation-account-row">
        <text class="confirmation-row-icon" aria-hidden="true">€</text>
        <view class="confirmation-row-content">
          <text>付款：{{ payments[quote.payment_method] }}</text>
          <text class="confirmation-caption">付款通道费 €{{ formatAmount(quote.channel_fee_minor) }}</text>
        </view>
        <button class="inline-action accent" :disabled="busy" @tap="$emit('payment')">更换</button>
      </view>

      <view v-if="needsFundingCard" class="card confirmation-card funding-card">
        <text class="funding-title">付款银行卡</text>
        <view class="funding-field">
          <text>持卡人姓名</text>
          <input v-model="cardHolder" aria-label="付款卡持卡人姓名" autocomplete="off" :maxlength="64" :disabled="busy || expired" />
        </view>
        <view class="funding-field">
          <text>卡号</text>
          <input v-model="cardNumber" type="number" aria-label="付款卡卡号" autocomplete="off" :maxlength="19" :disabled="busy || expired" />
        </view>
        <view class="funding-expiry">
          <view class="funding-field">
            <text>有效期月份</text>
            <input v-model="expiryMonth" type="number" placeholder="MM" aria-label="有效期月份" autocomplete="off" :maxlength="2" :disabled="busy || expired" />
          </view>
          <view class="funding-field">
            <text>有效期年份</text>
            <input v-model="expiryYear" type="number" placeholder="YYYY" aria-label="有效期年份" autocomplete="off" :maxlength="4" :disabled="busy || expired" />
          </view>
          <view class="funding-field">
            <text>安全码</text>
            <input v-model="cvc" type="number" password aria-label="付款卡安全码" autocomplete="off" :maxlength="3" :disabled="busy || expired" />
          </view>
        </view>
      </view>

      <view class="card confirmation-card">
        <view class="line"><text>汇款手续费</text><text>€{{ formatAmount(quote.base_fee_minor) }}</text></view>
        <view v-if="quote.discount_minor" class="line"><text>优惠减免</text><text>−€{{ formatAmount(quote.discount_minor) }}</text></view>
        <view class="line"><text>{{ quote.payment_method === 'sepa' ? '银行转账通道费' : '付款通道费' }}</text><text>€{{ formatAmount(quote.channel_fee_minor) }}</text></view>
        <view class="line confirmation-total"><text>合计支付</text><text>€{{ formatAmount(quote.total_payable_minor) }}</text></view>
      </view>
      <view class="confirmation-notice">
        <text>资金来源 {{ fundSources.find(item => item.value === declaration.source_of_funds)?.label }}</text>
        <text>汇款用途 {{ transferPurposes.find(item => item.value === declaration.purpose)?.label }}</text>
        <text v-if="declaration.explanation">{{ declaration.explanation }}</text>
        <text v-if="quote.payment_notice">{{ quote.payment_notice }}</text>
        <text v-if="quote.expires_at">
          报价有效至 {{ formatRemitTimestamp(quote.expires_at * 1000, 'time') }}
        </text>
        <text v-if="quote.simulated" class="confirmation-simulation">模拟订单，不会扣款。</text>
      </view>
    </view>

    <view class="footer confirmation-actions">
      <text v-if="expired" class="hint offer" role="alert">报价已过期，请返回重新报价</text>
      <text v-else-if="cardError || error" class="hint offer" role="alert">{{ cardError || error }}</text>
      <button v-if="!expired" class="primary" :disabled="busy" @tap="confirm">{{ submitLabel }}</button>
    </view>
  </view>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { formatAmount, formatRemitTimestamp } from './previewOrder';
import { fundSources, transferPurposes, type RemittanceDeclaration } from './remittanceDeclaration';
import type { FundingCard } from './fundingCard';

const props = defineProps<{
  quote: {
    principal_minor: number;
    payout_minor: number;
    rate_ten_thousandths: number;
    payment_method: 'sepa' | 'applePay' | 'card' | 'ideal';
    payout_method: 'bank' | 'wechat';
    base_fee_minor: number;
    discount_minor: number;
    channel_fee_minor: number;
    total_payable_minor: number;
    eta: string;
    payment_notice: string;
    expires_at?: number;
    simulated?: boolean;
    sandbox_bank_recipient?: boolean;
    bank_recipient_at_checkout?: boolean;
  };
  accountLabel: string;
  simulatedRecipient?: boolean;
  declaration: RemittanceDeclaration;
  busy: boolean;
  error: string;
  pageVisible: boolean;
}>();
const emit = defineEmits<{ confirm: [fundingCard?: FundingCard]; account: []; payment: [] }>();
const payments = { sepa: 'SEPA 银行转账', applePay: 'Apple Pay', card: '借记卡 / 信用卡', ideal: 'iDEAL' };
const clock = ref(Date.now());
const expired = computed(() => !props.quote.expires_at || clock.value >= props.quote.expires_at * 1000);
const needsFundingCard = computed(() => props.quote.payment_method === 'card'
  && (props.quote.bank_recipient_at_checkout === true || props.quote.sandbox_bank_recipient === true));
const cardHolder = ref('');
const cardNumber = ref('');
const expiryMonth = ref('');
const expiryYear = ref('');
const cvc = ref('');
const cardError = ref('');
const accountStatus = computed(() => {
  if (props.quote.bank_recipient_at_checkout || props.quote.sandbox_bank_recipient) return '提交订单时核验';
  if (!props.quote.simulated) return '本人已核验账户';
  return props.simulatedRecipient ? '模拟收款人' : '模拟本人账户';
});
const submitLabel = computed(() => {
  if (props.busy) return '提交中…';
  if (needsFundingCard.value) return `确认付款 €${formatAmount(props.quote.total_payable_minor)}`;
  if (props.quote.payment_method === 'sepa' && props.quote.bank_recipient_at_checkout) return '确认并查看转账信息';
  return props.quote.simulated ? '创建模拟订单' : '确认并继续';
});
let timer: ReturnType<typeof setInterval> | undefined;

function confirm() {
  clock.value = Date.now();
  if (props.busy || expired.value) return;
  if (!needsFundingCard.value) {
    emit('confirm');
    return;
  }

  const holder = cardHolder.value.trim();
  if (!holder || !/^\d{12,19}$/.test(cardNumber.value)) {
    cardError.value = '请核对付款卡持卡人姓名和卡号';
    return;
  }
  if (!/^(0[1-9]|1[0-2])$/.test(expiryMonth.value) || !/^\d{4}$/.test(expiryYear.value)) {
    cardError.value = '请输入两位有效期月份和四位有效期年份';
    return;
  }
  if (!/^\d{3}$/.test(cvc.value)) {
    cardError.value = '请输入三位安全码';
    return;
  }
  const fundingCard: FundingCard = {
    card_holder: holder,
    card_number: cardNumber.value,
    expiration_month: expiryMonth.value,
    expiration_year: expiryYear.value,
    cvc: cvc.value,
  };
  clearFundingCard();
  emit('confirm', fundingCard);
}

function clearFundingCard() {
  cardHolder.value = '';
  cardNumber.value = '';
  expiryMonth.value = '';
  expiryYear.value = '';
  cvc.value = '';
  cardError.value = '';
}

watch([cardHolder, cardNumber, expiryMonth, expiryYear, cvc], () => { cardError.value = ''; });
watch(expired, (value) => {
  if (value) clearFundingCard();
});
watch(() => props.pageVisible, () => { clock.value = Date.now(); });
onMounted(() => {
  timer = setInterval(() => { clock.value = Date.now(); }, 1000);
});
onUnmounted(() => { clearInterval(timer); });
</script>

<style scoped>
.order-confirmation { flex: 1; display: flex; flex-direction: column; }
.confirmation-content { display: grid; gap: 20rpx; padding: 32rpx 32rpx 24rpx; }
.confirmation-card { display: grid; gap: 22rpx; padding: 28rpx; overflow-wrap: anywhere; }
.confirmation-quote-card { min-height: 283rpx; gap: 18rpx; align-content: center; }
.confirmation-caption { display: block; color: #777; font-size: 24rpx; }
.confirmation-amounts {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  align-items: center;
  gap: 16rpx;
}
.confirmation-money { display: block; font-size: 44rpx; font-weight: 700; overflow-wrap: anywhere; }
.confirmation-arrow { color: #303030; font-size: 56rpx; line-height: 1; }
.confirmation-receiving { text-align: right; }
.confirmation-rate {
  box-sizing: border-box;
  min-height: 82rpx;
  padding: 16rpx 22rpx;
  border-radius: 22rpx;
  color: var(--remit-accent);
  background: #f8f7ff;
  font-size: 24rpx;
}
.confirmation-account-row { min-height: 128rpx; align-items: center; padding: 20rpx 24rpx; }
.confirmation-row-icon {
  display: grid;
  place-items: center;
  flex: 0 0 82rpx;
  height: 82rpx;
  border-radius: 26rpx;
  background: #eeebff;
  color: var(--remit-accent);
  font-size: 36rpx;
  font-weight: 700;
}
.confirmation-row-icon image { width: 42rpx; height: 42rpx; }
.confirmation-row-content { display: grid; flex: 1; min-width: 0; gap: 8rpx; overflow-wrap: anywhere; }
.confirmation-account-row button { flex-shrink: 0; }
.funding-title { font-weight: 700; }
.funding-field { display: grid; gap: 10rpx; min-width: 0; font-size: 24rpx; }
.funding-field input {
  box-sizing: border-box;
  width: 100%;
  min-height: 76rpx;
  padding: 0 20rpx;
  border: 1rpx solid #e1e1e7;
  border-radius: 18rpx;
  font-size: 28rpx;
}
.funding-expiry { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16rpx; }
.confirmation-total { border-top: 1rpx solid #e1e1e7; padding-top: 24rpx; }
.confirmation-total > :last-child { font-size: 36rpx; font-weight: 700; }
.confirmation-notice {
  display: flex;
  flex-wrap: wrap;
  gap: 8rpx 22rpx;
  padding: 18rpx 22rpx;
  border-radius: 24rpx;
  background: #edf8f2;
  color: #367d5c;
  font-size: 22rpx;
}
.confirmation-simulation {
  flex-basis: 100%;
  font-weight: 600;
}
.confirmation-actions {
  position: sticky;
  bottom: 0;
  padding-bottom: max(72rpx, env(safe-area-inset-bottom));
  background: var(--remit-light-surface);
}
</style>
