<template>
  <scroll-view
    class="remit-refresh-scroll"
    scroll-y
    :scroll-into-view="scrollIntoView"
    :refresher-enabled="enabled"
    :refresher-triggered="refreshing"
    refresher-background="transparent"
    @refresherrefresh="pull"
  >
    <view class="remit-scroll-content"><slot /></view>
  </scroll-view>
</template>

<script setup lang="ts">
import { nextTick, ref } from 'vue';

const props = withDefaults(defineProps<{
  refresh: () => Promise<void> | void;
  enabled?: boolean;
  scrollIntoView?: string;
}>(), {
  enabled: true,
});
const refreshing = ref(false);

async function pull() {
  if (refreshing.value) return;
  refreshing.value = true;
  try {
    // 即使请求被当前忙碌状态拦下，也让 scroll-view 收到完整的开始与结束状态。
    await nextTick();
    if (props.enabled) await props.refresh();
  } finally {
    refreshing.value = false;
  }
}
</script>

<style scoped>
.remit-refresh-scroll {
  flex: 1;
  height: 0;
  min-height: 0;
  width: 100%;
}
.remit-scroll-content {
  display: flex;
  flex-direction: column;
  min-height: 100%;
}
</style>
