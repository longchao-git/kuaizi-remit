<template>
  <web-view v-if="useBundledPrivacy" src="/static/privacy.html" />
  <view v-else class="agreement-content">
    <template v-if="!loading && error">
      <text>{{ error }}</text>
      <button size="mini" @tap="load">重试</button>
      <button v-if="kind === 'privacy'" size="mini" @tap="showBundledPrivacy = true">查看内置隐私政策</button>
    </template>
    <text v-else-if="!loading && document" class="agreement-body" selectable>{{ document.body }}</text>
    <RemitEmptyState v-else-if="!loading" class="agreement-empty" :title="title + '尚未发布'" />
  </view>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';
import { onHide, onLoad, onShow } from '@dcloudio/uni-app';
import request from '@/request/http';
import RemitEmptyState from './RemitEmptyState.vue';
import { useRemitLoading } from './useRemitLoading';

interface PublishedDocument {
  body: string;
}

const kind = ref<'terms' | 'privacy'>('privacy');
const document = ref<PublishedDocument | null>(null);
const loading = ref(true);
const pageVisible = ref(false);
useRemitLoading(() => loading.value && pageVisible.value);
const error = ref('');
const showBundledPrivacy = ref(false);
const title = computed(() => kind.value === 'terms' ? '用户协议' : '隐私政策');
const useBundledPrivacy = computed(() => kind.value === 'privacy' && (
  showBundledPrivacy.value || (!loading.value && !error.value && !document.value)
));

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const result = await request.get<{ document: PublishedDocument | null }>(
      'app/agreements/' + kind.value, {}, { handleUnauthorized: false },
    );
    document.value = result.document;
  } catch {
    error.value = '读取' + title.value + '失败，请重试';
  } finally {
    loading.value = false;
  }
}

onLoad((options) => {
  kind.value = options?.kind === 'terms' ? 'terms' : 'privacy';
  uni.setNavigationBarTitle({ title: title.value });
  void load();
});
onShow(() => { pageVisible.value = true; });
onHide(() => { pageVisible.value = false; });
</script>

<style scoped>
.agreement-content { display: flex; flex-direction: column; gap: 24rpx; padding: 36rpx; }
.agreement-empty { min-height: calc(100vh - 72rpx); }
.agreement-body { font-size: 30rpx; line-height: 1.7; white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
