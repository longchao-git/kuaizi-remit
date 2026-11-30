<template>
  <view class="remit-empty" role="status">
    <view class="remit-empty-graphic" aria-hidden="true">
      <image class="remit-empty-image" :src="image" mode="aspectFit" />
    </view>
    <text class="remit-empty-title">{{ title }}</text>
  </view>
</template>

<script setup lang="ts">
withDefaults(defineProps<{ title: string; image?: string }>(), {
  image: '/static/remit/document.svg',
});
</script>

<style scoped>
.remit-empty {
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  margin: auto;
  width: 100%;
  min-height: 280rpx;
  padding: 32rpx 24rpx;
  gap: 24rpx;
  text-align: center;
}
.remit-empty-graphic {
  display: grid;
  place-items: center;
  width: 124rpx;
  height: 124rpx;
  border-radius: 40rpx;
  background: #ece9ff;
}
.remit-empty-image {
  width: 68rpx;
  height: 68rpx;
}
.remit-empty-title {
  color: #6d7180;
  font-size: 28rpx;
  line-height: 1.5;
}
</style>
