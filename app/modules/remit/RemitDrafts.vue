<template>
  <RemitRefreshScroll :refresh="() => load(page, false)">
    <view class="body draft-list remit-scroll-body">
      <text v-if="error" class="description offer" role="alert">{{ error }}</text>
      <RemitEmptyState v-else-if="hasLoaded && !busy && !items.length" title="暂无汇款草稿" />
      <view v-for="draft in items" :key="draft.record_no" class="card draft-card">
        <text class="draft-amount">€{{ formatAmount(draft.principal_minor) }}</text>
        <text class="description">{{ payments[draft.payment_method] }} · {{ payouts[draft.payout_method] }}</text>
        <text class="description">{{ formatRemitTimestamp(draft.draft_saved_at) }}</text>
        <view class="line">
          <button class="inline-action accent" :disabled="busy" @tap="$emit('resume', draft)">继续试算</button>
          <button class="inline-action" :disabled="busy" @tap="confirmRemove(draft)">移除草稿</button>
        </view>
      </view>
      <view v-if="pages > 1" class="line">
        <button class="inline-action" :disabled="busy || page <= 1" @tap="load(page - 1)">上一页</button>
        <text>{{ page }} / {{ pages }}</text>
        <button class="inline-action" :disabled="busy || page >= pages" @tap="load(page + 1)">下一页</button>
      </view>
    </view>
  </RemitRefreshScroll>
</template>

<script lang="ts">
import type { RemittanceDeclaration } from './remittanceDeclaration';
export interface RemitDraft {
  record_no: string;
  principal_minor: number;
  payment_method: 'sepa' | 'applePay' | 'card';
  payout_method: 'wechat' | 'bank';
  draft_saved_at: string;
  declaration?: RemittanceDeclaration;
}
</script>

<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import request, { UnauthorizedError } from '@/request/http';
import { formatAmount, formatRemitTimestamp } from './previewOrder';
import { useRemitLoading } from './useRemitLoading';
import RemitEmptyState from './RemitEmptyState.vue';
import RemitRefreshScroll from './RemitRefreshScroll.vue';

const props = defineProps<{ pageVisible: boolean }>();
const emit = defineEmits<{ expired: []; resume: [draft: RemitDraft] }>();
const items = ref<RemitDraft[]>([]);
const hasLoaded = ref(false);
const busy = ref(false);
const foregroundBusy = ref(false);
useRemitLoading(() => foregroundBusy.value && props.pageVisible);
const error = ref('');
const page = ref(1);
const pages = ref(0);
const options = { handleUnauthorized: false };
const payments = { sepa: 'SEPA 转账', applePay: 'Apple Pay', card: '银行卡付款' };
const payouts = { wechat: '微信收款', bank: '银行卡收款' };
let active = true;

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
    else error.value = reason instanceof Error ? reason.message : '操作失败，请重试';
  } finally {
    foregroundBusy.value = false;
    busy.value = false;
  }
}

async function query(next: number) {
  const result = await request.get<{ list: RemitDraft[]; page: number; total_pages: number }>(
    'app/remittance/drafts', { page: next }, options,
  );
  if (!active) return;
  if (next > 1 && next > result.total_pages) {
    await query(Math.max(1, result.total_pages));
    return;
  }
  items.value = result.list;
  hasLoaded.value = true;
  page.value = result.page;
  pages.value = result.total_pages;
}

function load(next: number, showLoading = true) {
  return run(() => query(next), showLoading);
}

function confirmRemove(draft: RemitDraft) {
  uni.showModal({
    title: '移除草稿',
    content: '从我的汇款草稿中移除这条记录？',
    success: ({ confirm }) => {
      if (confirm) {
        void run(async () => {
          await request.post(`app/remittance/drafts/${draft.record_no}/remove`, {}, options);
          await query(page.value);
        });
      }
    },
  });
}

onMounted(() => load(1));
onUnmounted(() => { active = false; });
</script>

<style scoped>
.draft-list { gap: 20rpx; padding-bottom: 32rpx; }
.draft-card { display: grid; gap: 12rpx; padding: 22rpx; }
.draft-amount { font-size: 34rpx; font-weight: 700; }
</style>
