<template>
  <view class="receipt-page">
    <scroll-view scroll-y class="receipt-scroll">
      <view class="body receipt-content">
        <text v-if="loading" class="description" role="status">正在读取电子回单…</text>
        <view v-else-if="receipt" class="card receipt-card">
          <view class="receipt-heading">
            <text class="heading">{{ receipt.title }}</text>
            <text class="receipt-status">{{ receipt.status }}</text>
          </view>
          <view v-for="(value, label) in receipt.fields" :key="label" class="receipt-line">
            <text class="receipt-label">{{ label }}</text>
            <text class="receipt-value">{{ value }}</text>
          </view>
          <text class="description receipt-issuer">出具方　筷子闪汇</text>
        </view>
      </view>
    </scroll-view>
    <view class="footer receipt-actions">
      <text v-if="error" class="hint offer" role="alert">{{ error }}</text>
      <text v-else-if="downloaded" class="description" role="status">PDF 已下载</text>
      <!-- #ifdef APP-PLUS || H5 -->
      <button v-if="receipt" class="primary" :disabled="downloading" @tap="downloadPdf">
        {{ downloading ? '正在下载…' : '下载 PDF' }}
      </button>
      <!-- #endif -->
      <button v-if="!receipt && !loading" class="secondary" @tap="loadReceipt">重新查询</button>
    </view>
  </view>
</template>

<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import { downloadMemberFile, MemberDownloadError } from '@/request/member-file-download';
import request, { UnauthorizedError } from '@/request/http';
import { getErrorMessage } from '@/shared/utils/error';

interface Receipt {
  reference: string;
  title: string;
  status: string;
  fields: Record<string, string>;
}

const props = defineProps<{ reference: string }>();
const emit = defineEmits<{ expired: []; unavailable: [] }>();
const receipt = ref<Receipt>();
const loading = ref(false);
const downloading = ref(false);
const downloaded = ref(false);
const error = ref('');
let active = true;

function path() {
  return `app/remittance/orders/${props.reference}/receipt`;
}

function showError(reason: unknown, fallback: string) {
  if (!active) return;
  if (reason instanceof UnauthorizedError) {
    emit('expired');
    return;
  }
  error.value = getErrorMessage(reason, fallback);
}

async function loadReceipt() {
  if (loading.value) return;
  loading.value = true;
  error.value = '';
  try {
    const result = await request.get<Receipt>(path(), {}, { handleUnauthorized: false });
    if (!active) return;
    if (result.reference !== props.reference) throw new Error('无法核对电子回单所属订单');
    receipt.value = result;
  } catch (reason) {
    showError(reason, '无法打开电子回单，请稍后重试');
  } finally {
    loading.value = false;
  }
}

async function downloadPdf() {
  if (!receipt.value || downloading.value) return;
  downloading.value = true;
  downloaded.value = false;
  error.value = '';
  try {
    const file = await downloadMemberFile({
      path: `${path()}.pdf`,
      filename: `kuaizi-remit-${props.reference}.pdf`,
      mediaType: 'application/pdf',
      errorMessage: 'PDF 下载失败，请稍后重试',
      unavailableMessage: '当前订单状态暂不提供电子回单',
    });
    if (!active) return;
    downloaded.value = true;
    // #ifdef APP-PLUS
    if (file) plus.runtime.openFile(file, {}, () => {
      if (active) error.value = 'PDF 已下载，请使用系统文件管理器打开';
    });
    // #endif
  } catch (reason) {
    if (active && reason instanceof MemberDownloadError && (reason.status === 404 || reason.status === 409)) {
      receipt.value = undefined;
      emit('unavailable');
    }
    showError(reason, 'PDF 下载失败，请稍后重试');
  } finally {
    downloading.value = false;
  }
}

onMounted(loadReceipt);
onUnmounted(() => { active = false; });
</script>

<style scoped>
.receipt-page { display: flex; flex: 1; min-height: 0; flex-direction: column; }
.receipt-scroll { flex: 1; min-height: 0; }
.receipt-content { padding: 36rpx 32rpx 28rpx; }
.receipt-card { padding: 32rpx; }
.receipt-heading { display: grid; gap: 10rpx; margin-bottom: 18rpx; }
.receipt-status { color: #237459; font-size: 24rpx; }
.receipt-line { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); gap: 20rpx; padding: 20rpx 0; border-bottom: 1px solid #e2e3ec; }
.receipt-label { font-size: 24rpx; color: #505367; }
.receipt-value { font-size: 24rpx; text-align: right; overflow-wrap: anywhere; }
.receipt-issuer { display: block; margin-top: 24rpx; }
.receipt-actions { display: grid; flex-shrink: 0; gap: 12rpx; }
</style>
