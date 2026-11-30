<template>
  <ChoiceSheet title="选择图片来源" :options="sources" @select="selectSource" @close="$emit('close')" />
</template>

<script setup lang="ts">
import ChoiceSheet from './ChoiceSheet.vue';

const emit = defineEmits<{ close: []; select: [source: 'camera' | 'album'] }>();
const sources = [
  { value: 'camera', label: '拍照' },
  { value: 'album', label: '从相册选择' },
] as const;

function selectSource(value: string) {
  const source = sources.find(item => item.value === value);
  if (source) emit('select', source.value);
}
</script>
