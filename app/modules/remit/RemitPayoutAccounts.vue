<template>
  <RemitRefreshScroll class="verified-accounts-page" :refresh="load">
    <view class="body verified-accounts-content">
      <text class="payout-note">{{ simulated ? '测试模式 · 请使用模拟姓名和账号尾号' : '银联卡建单成功后，收款人会自动保存到这里。' }}</text>
      <RemitSimulatedRecipients v-if="simulated" ref="recipients" :preferred-method="preferredMethod" @expired="emit('expired')" />
      <view v-for="group in groups" :key="group.method" class="payout-group">
        <text class="payout-group-title">{{ group.title }}</text>
        <text v-if="group.error" class="description" role="alert">{{ group.error }}</text>
        <template v-else-if="group.accounts">
          <view v-for="account in group.accounts" :key="account.reference" class="line card payout-item">
            <view class="payout-icon" aria-hidden="true">
              <text v-if="group.method === 'wechat'">微</text>
              <image v-else src="/static/remit/bank-card.svg" mode="aspectFit" />
            </view>
            <view class="payout-account-label">
              <text class="block">{{ account.label }}</text>
              <text class="description">{{ account.detail }}</text>
            </view>
          </view>
          <text v-if="!group.accounts.length" class="description">{{ group.emptyLabel }}</text>
          <view v-if="group.page && group.totalPages && group.totalPages > 1" class="line payout-pages">
            <button class="text-button" :disabled="loading || group.page <= 1" @tap="load(group.page - 1)">上一页</button>
            <button class="text-button" :disabled="loading || group.page >= group.totalPages" @tap="load(group.page + 1)">下一页</button>
          </view>
        </template>
      </view>
      <view class="payout-group">
        <text class="payout-group-title">其他到账方式</text>
        <view class="line card payout-item payout-unavailable">
          <view class="payout-icon" aria-hidden="true">支</view>
          <text class="payout-account-label">我的支付宝</text>
          <text class="pill">即将开放</text>
        </view>
      </view>
    </view>
  </RemitRefreshScroll>
</template>

<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import { UnauthorizedError } from '@/request/http';
import { getErrorMessage } from '@/shared/utils/error';
import RemitRefreshScroll from './RemitRefreshScroll.vue';
import RemitSimulatedRecipients from './RemitSimulatedRecipients.vue';
import { bankRecipientRelationships, listPayoutAccounts, listSavedBankCards } from './payoutAccounts';
import { useRemitLoading } from './useRemitLoading';

interface AccountGroup {
  method: 'bank' | 'wechat';
  title: string;
  emptyLabel: string;
  accounts?: { reference: string; label: string; detail: string }[];
  page?: number;
  totalPages?: number;
  error?: string;
}

const emit = defineEmits<{ expired: [] }>();
const props = defineProps<{ pageVisible: boolean; simulated?: boolean; preferredMethod: 'bank' | 'wechat' }>();
const recipients = ref<InstanceType<typeof RemitSimulatedRecipients>>();
const groups = ref<AccountGroup[]>([
  { method: 'wechat', title: '我的微信支付', emptyLabel: '暂无已核验账户' },
  props.simulated
    ? { method: 'bank', title: '我的国内银行卡', emptyLabel: '暂无已核验账户' }
    : { method: 'bank', title: '常用收款人', emptyLabel: '暂无常用收款人' },
]);
const loading = ref(false);
let active = true;

useRemitLoading(() => loading.value && props.pageVisible);

async function load(page?: number) {
  if (!active || loading.value) return;
  loading.value = true;
  const targets = page === undefined ? groups.value : groups.value.filter(group => group.method === 'bank');
  const [results] = await Promise.all([
    Promise.allSettled(targets.map(async (group) => {
      if (group.method === 'bank' && !props.simulated) {
        const cards = await listSavedBankCards(page);
        return {
          accounts: cards.list.map(card => ({
            reference: card.reference,
            label: `${card.last_name} ${card.first_name} · ${card.masked_account}`,
            detail: bankRecipientRelationships[card.relationship],
          })),
          page: cards.page,
          totalPages: cards.total_pages,
        };
      }
      const accounts = await listPayoutAccounts(group.method);
      return {
        accounts: accounts.filter(account => !account.revision).map(account => ({
          reference: account.reference,
          label: account.label,
          detail: account.relationship === '01' ? '模拟本人账户' : '本人已核验账户',
        })),
        page: undefined,
        totalPages: undefined,
      };
    })),
    page === undefined ? recipients.value?.load() : undefined,
  ]);
  if (!active) return;
  loading.value = false;
  if (results.some(result => result.status === 'rejected' && result.reason instanceof UnauthorizedError)) {
    emit('expired');
    return;
  }
  results.forEach((result, index) => {
    const group = targets[index];
    if (result.status === 'fulfilled') {
      Object.assign(group, result.value);
      group.error = undefined;
    } else {
      group.error = getErrorMessage(result.reason, group.method === 'bank' && !props.simulated ? '暂无法读取常用收款人' : '暂无法读取本人到账账户');
    }
  });
}

defineExpose({ back: () => recipients.value?.back() ?? false });
onMounted(load);
onUnmounted(() => { active = false; });
</script>

<style scoped>
.verified-accounts-content {
  box-sizing: border-box;
  width: 100%;
  padding: 32rpx 40rpx 72rpx;
}
.payout-note {
  display: block;
  padding: 26rpx 24rpx;
  border-radius: 28rpx;
  background: #e7f6ee;
  color: #267552;
  font-size: 26rpx;
  line-height: 1.45;
}
.payout-group { display: grid; gap: 16rpx; margin-top: 28rpx; }
.payout-group-title { color: #565965; font-size: 28rpx; }
.payout-item {
  justify-content: flex-start;
  gap: 24rpx;
  min-height: 120rpx;
  padding: 16rpx 24rpx;
}
.payout-icon {
  display: grid;
  place-items: center;
  flex: 0 0 80rpx;
  height: 80rpx;
  border-radius: 24rpx;
  background: #eeebff;
  color: var(--remit-accent);
  font-weight: 700;
}
.payout-icon image { width: 44rpx; height: 44rpx; }
.payout-account-label { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.payout-unavailable { opacity: .65; }
</style>
