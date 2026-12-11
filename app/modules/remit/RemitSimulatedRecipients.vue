<template>
  <view class="recipients">
    <view class="line recipient-heading">
      <text class="section-title">模拟收款人</text>
      <button v-if="!editing" class="recipient-link" :disabled="loading" @tap="open()">新增收款人</button>
    </view>
    <view v-if="editing" class="card recipient-form">
      <text class="block">{{ editing.revision ? '编辑收款人' : '新增收款人' }}</text>
      <input v-model.trim="editing.name" class="recipient-input" maxlength="64" :disabled="saving"
        placeholder="模拟收款人姓名" aria-label="模拟收款人姓名" />
      <text class="description">与收款人的关系</text>
      <view class="recipient-options" role="group" aria-label="收款人关系">
        <button v-for="value in relationshipOptions" :key="value" class="recipient-option"
          :class="{ selected: editing.relationship === value }" :aria-pressed="editing.relationship === value"
          :disabled="saving" @tap="editing.relationship = value">{{ recipientRelationships[value] }}</button>
      </view>
      <view class="recipient-options" role="group" aria-label="到账方式">
        <button v-for="method in methods" :key="method.value" class="recipient-option"
          :class="{ selected: editing.payout_method === method.value }" :aria-pressed="editing.payout_method === method.value"
          :disabled="saving" @tap="editing.payout_method = method.value">{{ method.label }}</button>
      </view>
      <input v-model.trim="editing.account_hint" class="recipient-input" type="number" maxlength="4" :disabled="saving"
        placeholder="模拟账号尾号（4 位）" aria-label="模拟账号尾号" />
      <text v-if="error" class="description error" role="alert">{{ error }}</text>
      <button class="primary" :disabled="saving" @tap="save">{{ saving ? '保存中' : '保存收款人' }}</button>
    </view>
    <template v-else>
      <text v-if="error" class="description error" role="alert">{{ error }}</text>
      <text v-else-if="!loading && !rows.length" class="description">暂无模拟收款人</text>
      <text v-if="selectable && rows.length" class="description">点击收款人即可选中并返回</text>
      <view v-for="row in rows" :key="row.reference" class="card line recipient-row"
        :class="{ 'is-selectable': canPick(row), 'is-selected': canPick(row) && row.reference === selectedReference }">
        <view class="recipient-name" :role="canPick(row) ? 'button' : undefined" @tap="pick(row)">
          <text class="block">{{ row.name }} · {{ recipientRelationships[row.relationship] }}</text>
          <text class="description">{{ row.payout_method === 'bank' ? '银行卡' : '微信' }} · {{ row.account_hint }}{{
            selectable && !canPick(row) ? '（与当前到账方式不同）' : '' }}</text>
        </view>
        <button class="recipient-link" @tap="open(row)">编辑</button>
      </view>
    </template>
  </view>
</template>

<script setup lang="ts">
import { onUnmounted, ref } from 'vue';
import { UnauthorizedError } from '@/request/http';
import { getErrorMessage } from '@/shared/utils/error';
import { makeRequestId } from '@/shared/utils/requestId';
import { listSimulatedRecipients, recipientRelationships, saveSimulatedRecipient, type RecipientInput, type RecipientRelationship, type SimulatedRecipient } from './payoutAccounts';

const props = defineProps<{ preferredMethod: RecipientInput['payout_method']; selectable?: boolean; selectedReference?: string }>();
const emit = defineEmits<{ expired: []; select: [reference: string] }>();
const relationshipOptions = ['04', '03', '02', '12'] as const;
const methods = [{ value: 'bank', label: '银行卡' }, { value: 'wechat', label: '微信' }] as const;
const rows = ref<SimulatedRecipient[]>([]);
const editing = ref<Omit<RecipientInput, 'relationship'> & { reference: string; relationship?: RecipientRelationship; revision?: string }>();
const loading = ref(false);
const saving = ref(false);
const error = ref('');
let active = true;

function failed(reason: unknown, fallback: string) {
  if (!active) return;
  if (reason instanceof UnauthorizedError) emit('expired');
  else error.value = getErrorMessage(reason, fallback);
}

async function load() {
  if (loading.value || editing.value) return;
  loading.value = true;
  error.value = '';
  try {
    const data = await listSimulatedRecipients();
    if (active) rows.value = data;
  } catch (reason) {
    failed(reason, '读取模拟收款人失败');
  } finally {
    loading.value = false;
  }
}

function open(row?: SimulatedRecipient) {
  error.value = '';
  editing.value = row ? { ...row } : {
    reference: makeRequestId(), name: '', payout_method: props.preferredMethod, account_hint: '',
  };
}

function canPick(row: SimulatedRecipient): boolean {
  return Boolean(props.selectable) && row.payout_method === props.preferredMethod;
}

function pick(row: SimulatedRecipient) {
  if (canPick(row) && !saving.value) emit('select', row.reference);
}

function back(): boolean {
  if (saving.value) return true;
  if (!editing.value) return false;
  editing.value = undefined;
  error.value = '';
  return true;
}

async function save() {
  if (!editing.value || saving.value) return;
  const { reference, name, relationship, payout_method, account_hint, revision } = editing.value;
  if (!name || !relationship || !/^\d{4}$/.test(account_hint)) {
    error.value = '请填写模拟姓名、收款人关系和 4 位账号尾号';
    return;
  }
  saving.value = true;
  error.value = '';
  try {
    const row = await saveSimulatedRecipient(reference, { name, relationship, payout_method, account_hint, revision });
    if (!active) return;
    rows.value = [row, ...rows.value.filter(item => item.reference !== row.reference)];
    editing.value = undefined;
    // 从选择收款人进来新增的，保存后直接选中并返回。
    if (!revision) pick(row);
  } catch (reason) {
    failed(reason, '保存模拟收款人失败');
  } finally {
    saving.value = false;
  }
}

defineExpose({ back, load });
onUnmounted(() => { active = false; });
</script>

<style scoped>
.recipients { display: grid; gap: 16rpx; margin: 24rpx 0 28rpx; }
.recipient-heading { gap: 16rpx; }
.recipient-form { display: grid; gap: 18rpx; padding: 24rpx; }
.recipient-row { gap: 16rpx; padding: 20rpx 24rpx; }
.recipient-name { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.recipient-row.is-selectable { border: 2rpx solid transparent; }
.recipient-row.is-selected { border-color: var(--remit-accent); background: #f6f4ff; }
.recipient-input { box-sizing: border-box; width: 100%; height: 80rpx; border-radius: 18rpx; padding: 0 18rpx; background: #f5f5f7; font-size: 26rpx; }
.recipient-options { display: flex; flex-wrap: wrap; gap: 10rpx; }
.recipient-option, .recipient-link { margin: 0; padding: 0 16rpx; line-height: 64rpx; font-size: 25rpx; border-radius: 16rpx; }
.recipient-link { flex-shrink: 0; background: transparent; color: var(--remit-accent); }
.recipient-option { background: #f5f5f7; }
.recipient-option.selected { color: var(--remit-accent); background: #eeebff; }
.recipient-link::after, .recipient-option::after { border: 0; }
</style>
