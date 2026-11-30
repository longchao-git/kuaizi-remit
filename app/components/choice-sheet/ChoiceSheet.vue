<template>
  <view class="choice-overlay">
    <view class="sheet-scrim" aria-hidden="true" @tap="$emit('close')" @touchmove.stop.prevent />
    <view ref="panel" class="choice-sheet" role="dialog" aria-modal="true" :aria-label="title">
      <view class="choice-header">
        <text>{{ title }}</text>
        <button
          class="choice-close"
          role="button"
          tabindex="0"
          hover-class="none"
          aria-label="关闭"
          @tap="$emit('close')"
        >
          <view class="choice-close-icon" aria-hidden="true" />
        </button>
      </view>
      <view v-if="options" class="choice-list" role="group" :aria-label="title">
        <button
          v-for="option in options"
          :key="option.value"
          class="choice-row"
          :class="{ 'is-selected': option.value === selected }"
          :aria-pressed="selected === undefined ? undefined : option.value === selected"
          role="button"
          tabindex="0"
          hover-class="none"
          @tap="$emit('select', option.value)"
        >
          <text>{{ option.label }}</text>
          <view v-if="selected !== undefined" class="choice-mark" aria-hidden="true" />
        </button>
      </view>
      <slot v-else />
    </view>
  </view>
</template>

<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref } from 'vue';

defineProps<{
  title: string;
  options?: readonly { value: string; label: string }[];
  selected?: string;
}>();
const emit = defineEmits<{ close: []; select: [value: string] }>();
const panel = ref<HTMLElement | { $el: HTMLElement }>();

// #ifdef H5
let previousFocus: HTMLElement | null = null;
let dialog: HTMLElement | null = null;

function handleKey(event: KeyboardEvent) {
  if (!dialog) return;
  if (event.key === 'Escape') {
    event.preventDefault();
    event.stopPropagation();
    emit('close');
    return;
  }
  const controls = Array.from(dialog.querySelectorAll<HTMLElement>('[tabindex="0"]:not([disabled])'));
  const target = document.activeElement;
  if (event.key === 'Tab') {
    const first = controls[0];
    const last = controls[controls.length - 1];
    if (!dialog.contains(target) || target === (event.shiftKey ? first : last)) {
      event.preventDefault();
      (event.shiftKey ? last : first)?.focus();
    }
  } else if ((event.key === 'Enter' || event.key === ' ') && target?.getAttribute('role') === 'button') {
    event.preventDefault();
    event.stopPropagation();
    if (!event.repeat && target instanceof HTMLElement && controls.includes(target)) {
      target.click();
    }
  }
}

onMounted(() => {
  previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  dialog = panel.value instanceof HTMLElement ? panel.value : panel.value?.$el ?? null;
  dialog?.querySelector<HTMLElement>('.choice-close')?.focus();
  document.addEventListener('keydown', handleKey, true);
});

onUnmounted(() => {
  document.removeEventListener('keydown', handleKey, true);
  void nextTick(() => previousFocus?.isConnected && previousFocus.focus({ preventScroll: true }));
});
// #endif
</script>

<style scoped>
.choice-overlay {
  position: fixed;
  inset: 0;
  z-index: 50;
  display: flex;
  align-items: flex-end;
  overscroll-behavior: contain;
}
.choice-overlay .sheet-scrim {
  position: absolute;
  inset: 0;
  background: rgba(0, 0, 0, .47);
  touch-action: none;
}
.choice-sheet {
  position: relative;
  display: flex;
  width: 100%;
  box-sizing: border-box;
  flex-direction: column;
  max-height: calc(100vh - var(--remit-status-inset, 0rpx) - 16rpx);
  max-height: calc(100dvh - var(--remit-status-inset, 0rpx) - 16rpx);
  padding: 0 32rpx max(32rpx, calc(16rpx + env(safe-area-inset-bottom, 0rpx)));
  overflow: hidden;
  border-radius: 40rpx 40rpx 0 0;
  background: #fff;
  box-shadow: 0 -12rpx 42rpx rgba(24, 20, 48, .12);
  color: #303030;
}
.choice-header {
  position: relative;
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  min-height: 108rpx;
  padding: 0 82rpx;
  font-size: 32rpx;
  font-weight: 600;
  line-height: 1.4;
  text-align: center;
}
.choice-close {
  position: absolute;
  top: 50%;
  right: 0;
  display: grid;
  width: 76rpx;
  height: 76rpx;
  padding: 0;
  place-items: center;
  border: 0;
  background: transparent;
  transform: translateY(-50%);
}
.choice-close::after,
.choice-row::after {
  border: 0;
}
.choice-close-icon {
  position: relative;
  width: 50rpx;
  height: 50rpx;
  border-radius: 50%;
  background: #f5f5f5;
}
.choice-close-icon::before,
.choice-close-icon::after {
  position: absolute;
  inset: 15rpx auto auto 24rpx;
  width: 2rpx;
  height: 20rpx;
  border-radius: 2rpx;
  background: #666;
  content: '';
  transform: rotate(45deg);
}
.choice-close-icon::after {
  transform: rotate(-45deg);
}
.choice-list {
  display: flex;
  min-height: 0;
  flex-direction: column;
  gap: 14rpx;
  padding: 4rpx;
  margin: -4rpx;
  overflow-y: auto;
  overscroll-behavior: contain;
}
.choice-row {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  gap: 24rpx;
  width: 100%;
  min-height: 92rpx;
  box-sizing: border-box;
  padding: 16rpx 24rpx;
  border: 2rpx solid #e1e1e7;
  border-radius: 28rpx;
  background: #fff;
  color: inherit;
  font-size: 28rpx;
  line-height: 1.45;
  text-align: left;
}
.choice-row.is-selected {
  border-color: var(--remit-accent, #5e51f1);
  background: #f8f7ff;
}
.choice-row:active {
  background: #f2efff;
}
.choice-mark {
  flex: 0 0 36rpx;
  height: 36rpx;
  box-sizing: border-box;
  border: 2rpx solid #b8b9c6;
  border-radius: 50%;
}
.is-selected .choice-mark {
  border: 10rpx solid var(--remit-accent, #5e51f1);
}
</style>
