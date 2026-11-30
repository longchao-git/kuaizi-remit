<template>
  <RemitRefreshScroll :refresh="() => load(page, false)">
    <view class="body coupon-list remit-scroll-body">
      <view class="line redemption">
        <input v-model="code" maxlength="64" placeholder="输入优惠码" aria-label="优惠码" @confirm="claim" />
        <button class="inline-action accent" :disabled="busy || !code.trim()" @tap="claim">兑换</button>
      </view>
      <text v-if="error" class="description offer" role="alert">{{ error }}</text>
      <RemitEmptyState v-if="!error && hasLoaded && !busy && !items.length" title="暂无优惠券" image="/static/remit/coupon.svg" />
      <view v-for="item in items" :key="item.id" class="card coupon">
        <text>{{ item.title }}</text>
        <text v-if="item.title !== couponBenefit(item)" class="description">{{ couponBenefit(item) }}</text>
        <text v-if="item.payout_method" class="description">适用{{ item.payout_method === 'wechat' ? '微信' : '银行卡' }}收款</text>
        <text class="description">有效期至 {{ formatRemitTimestamp(item.expires_at) }}</text>
        <button v-if="item.status === 'available'" class="inline-action accent" :disabled="busy" @tap="$emit('select', item)">使用此券</button>
        <button v-else-if="item.status === 'pending_claim'" class="inline-action accent" :disabled="busy" @tap="claimOffer(item.id)">领取优惠券</button>
        <text v-else class="description">{{ labels[item.status] }}</text>
      </view>
      <view v-if="pages > 1" class="line">
        <button class="inline-action" :disabled="busy || page <= 1" @tap="load(page - 1)">上一页</button>
        <text>{{ page }} / {{ pages }}</text>
        <button class="inline-action" :disabled="busy || page >= pages" @tap="load(page + 1)">下一页</button>
      </view>
    </view>
  </RemitRefreshScroll>
</template>

<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import request, { UnauthorizedError } from '@/request/http';
import { couponBenefit, type MemberCoupon } from './memberCoupon';
import { formatRemitTimestamp } from './previewOrder';
import { useRemitLoading } from './useRemitLoading';
import RemitEmptyState from './RemitEmptyState.vue';
import RemitRefreshScroll from './RemitRefreshScroll.vue';

const props = defineProps<{ pageVisible: boolean }>();
const emit = defineEmits<{ expired: []; select: [coupon: MemberCoupon] }>();
const options = { handleUnauthorized: false };
const busy = ref(false);
const foregroundBusy = ref(false);
useRemitLoading(() => foregroundBusy.value && props.pageVisible);
const hasLoaded = ref(false);
const error = ref('');
const code = ref('');
const items = ref<MemberCoupon[]>([]);
const labels: Record<MemberCoupon['status'], string> = {
  available: '可用', pending_claim: '待领取', expired: '已过期', revoked: '已撤销', reserved: '待付款', redeemed: '已核销',
};
const page = ref(1);
const pages = ref(0);
let active = true;

async function query(next: number) {
  const result = await request.get<{ list: MemberCoupon[]; page: number; total_pages: number }>('app/coupons', { page: next }, options);
  if (!active) return;
  items.value = result.list;
  hasLoaded.value = true;
  page.value = result.page;
  pages.value = result.total_pages;
}

async function run(action: () => Promise<void>, showLoading = true) {
  if (!active || busy.value) return;
  busy.value = true;
  foregroundBusy.value = showLoading;
  error.value = '';
  try {
    await action();
  } catch (reason) {
    if (!active) return;
    if (reason instanceof UnauthorizedError) emit('expired');
    error.value = reason instanceof Error ? reason.message : '操作失败，请重试';
  } finally {
    foregroundBusy.value = false;
    busy.value = false;
  }
}

function load(next: number, showLoading = true) {
  return run(() => query(next), showLoading);
}

async function claim() {
  if (!active || busy.value) return;
  const value = code.value.trim();
  if (!/^[a-z0-9]{20}$/i.test(value)) {
    error.value = '请输入 20 位字母或数字优惠码';
    return;
  }
  let claimed = false;
  await run(async () => {
    await request.post('app/coupons/claim', { code: value }, options);
    if (!active) return;
    code.value = '';
    claimed = true;
    await query(1);
  });
  if (active && claimed) uni.showToast({ title: '已领取优惠券', icon: 'success' });
}

async function claimOffer(id: string) {
  let claimed = false;
  await run(async () => {
    const coupon = await request.post<MemberCoupon>(`app/coupons/${encodeURIComponent(id)}/claim`, {}, options);
    if (!active) return;
    items.value = items.value.map(item => item.id === id ? coupon : item);
    claimed = true;
  });
  if (active && claimed) uni.showToast({ title: '已领取优惠券', icon: 'success' });
}

onMounted(() => void load(1));
onUnmounted(() => { active = false; });
</script>

<style scoped lang="scss">
.coupon-list { padding-bottom: 32rpx; }
.redemption { gap: 16rpx; margin-bottom: 24rpx; }
.redemption input { min-width: 0; flex: 1; padding: 16rpx; border-radius: 16rpx; background: #fff; }
.coupon { display: grid; gap: 12rpx; margin: 16rpx 0; padding: 20rpx; overflow-wrap: anywhere; }
</style>
