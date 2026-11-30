<template>
  <RemitRefreshScroll :refresh="() => load(false)">
    <view class="body tickets remit-scroll-body">
      <text v-if="error" class="description offer" role="alert">{{ error }}</text>
      <template v-if="detail">
        <view class="card ticket-card">
          <view class="line">
            <text class="ticket-subject">{{ detail.subject }}</text>
            <text class="pill">{{ labels[detail.status] }}</text>
          </view>
          <text v-if="detail.order_reference" class="ticket-meta">关联订单 {{ detail.order_reference }}</text>
          <text class="ticket-meta">工单 #{{ detail.id }}</text>
          <text class="ticket-body">{{ detail.body }}</text>
        </view>
        <view v-for="update in detail.updates" :key="update.version" class="card ticket-card">
          <view class="line"><text>客服回复</text><text class="pill">{{ labels[update.status] }}</text></view>
          <text class="ticket-body">{{ update.reply }}</text>
          <text class="ticket-meta">{{ formatRemitTimestamp(update.created_at) }}</text>
        </view>
      </template>
    </view>
  </RemitRefreshScroll>
</template>

<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import request, { UnauthorizedError } from '@/request/http';
import { formatRemitTimestamp } from './previewOrder';
import RemitRefreshScroll from './RemitRefreshScroll.vue';
import { useRemitLoading } from './useRemitLoading';

const labels = { open: '待处理', processing: '处理中', resolved: '已解决' };
type TicketStatus = keyof typeof labels;
interface TicketDetail {
  id: string;
  subject: string;
  status: TicketStatus;
  body: string;
  order_reference?: string;
  updates: { version: number; status: TicketStatus; reply: string; created_at: string }[];
}

const props = defineProps<{ ticketId: string; pageVisible: boolean }>();
const emit = defineEmits<{ expired: [] }>();
const detail = ref<TicketDetail>();
const error = ref('');
const foregroundBusy = ref(false);
useRemitLoading(() => foregroundBusy.value && props.pageVisible);
let busy = false;
let active = true;

async function load(showLoading = true) {
  if (!active || busy) return;
  busy = true;
  foregroundBusy.value = showLoading;
  error.value = '';
  try {
    const response = await request.get<TicketDetail>(
      `app/support/tickets/${encodeURIComponent(props.ticketId)}`, {}, { handleUnauthorized: false },
    );
    if (active) detail.value = response;
  } catch (reason) {
    if (!active) return;
    if (reason instanceof UnauthorizedError) emit('expired');
    else error.value = reason instanceof Error ? reason.message : '读取客服回复失败，请重试';
  } finally {
    foregroundBusy.value = false;
    busy = false;
  }
}

onMounted(() => { void load(); });
onUnmounted(() => { active = false; });
</script>

<style scoped>
.tickets {
  gap: 16rpx;
  padding-bottom: 32rpx;
}
.ticket-card {
  display: grid;
  gap: 12rpx;
  min-width: 0;
  padding: 24rpx;
  color: #171923;
}
.ticket-subject,
.ticket-body,
.ticket-meta {
  overflow-wrap: anywhere;
}
.ticket-subject {
  min-width: 0;
  font-size: 30rpx;
  font-weight: 700;
  line-height: 1.4;
}
.ticket-meta {
  color: #6d7180;
  font-size: 26rpx;
  line-height: 1.4;
}
.ticket-body { white-space: pre-wrap; }
.ticket-card .pill { flex-shrink: 0; }
</style>
