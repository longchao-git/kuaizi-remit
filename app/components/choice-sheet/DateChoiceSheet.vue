<template>
  <ChoiceSheet :title="title" @close="$emit('close')">
    <view class="date-sheet-body">
      <view class="date-columns">
        <view v-for="column in columns" :key="column.part" class="date-column" role="group" :aria-label="column.label">
          <text class="date-column-label">{{ column.label }}</text>
          <scroll-view class="date-options" scroll-y :scroll-top="scrollOffset(column.part, column.values)">
            <button
              v-for="item in column.values"
              :id="dateOptionId(column.part, item)"
              :key="item"
              class="date-option"
              :class="{ 'is-selected': date[column.part] === item }"
              :aria-pressed="date[column.part] === item"
              :aria-label="`${item}${column.label}`"
              :tabindex="date[column.part] === item ? 0 : -1"
              role="button"
              hover-class="none"
              @tap="selectPart(column.part, item)"
              @keydown="movePart($event, column.part, column.values)"
            >{{ item }}</button>
          </scroll-view>
        </view>
      </view>
      <button class="date-confirm" role="button" tabindex="0" hover-class="none" @tap="$emit('select', formatted)">
        确认
      </button>
    </view>
  </ChoiceSheet>
</template>

<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import ChoiceSheet from './ChoiceSheet.vue';

interface CalendarDate {
  year: number;
  month: number;
  day: number;
}
type DatePart = keyof CalendarDate;

const props = defineProps<{ title: string; value: string; min?: string; max?: string }>();
defineEmits<{ close: []; select: [date: string] }>();

function parseDate(value: string): CalendarDate {
  const [year, month, day] = value.split('-').map(Number);
  return { year, month, day };
}

function formatDate({ year, month, day }: CalendarDate) {
  return `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

const minimum = computed(() => parseDate(props.min ?? '1900-01-01'));
const maximum = computed(() => parseDate(props.max ?? '2100-12-31'));

function clampDate(value: CalendarDate): CalendarDate {
  const { year, month, day } = value;
  const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
  const normalized = { year, month, day: Math.min(day, lastDay) };
  const formatted = formatDate(normalized);
  if (formatted < formatDate(minimum.value)) return minimum.value;
  if (formatted > formatDate(maximum.value)) return maximum.value;
  return normalized;
}

const now = new Date();
const rowHeight = uni.getSystemInfoSync().windowWidth * 64 / 750;
const date = ref(clampDate(props.value
  ? parseDate(props.value)
  : { year: now.getFullYear(), month: now.getMonth() + 1, day: now.getDate() }));
const formatted = computed(() => formatDate(date.value));

function range(first: number, last: number) {
  return Array.from({ length: last - first + 1 }, (_, index) => first + index);
}

const columns = computed(() => {
  const { year, month } = date.value;
  const min = minimum.value;
  const max = maximum.value;
  const firstMonth = year === min.year ? min.month : 1;
  const lastMonth = year === max.year ? max.month : 12;
  const firstDay = year === min.year && month === min.month ? min.day : 1;
  const lastDay = year === max.year && month === max.month ? max.day : new Date(Date.UTC(year, month, 0)).getUTCDate();
  return [
    { part: 'year', label: '年', values: range(min.year, max.year) },
    { part: 'month', label: '月', values: range(firstMonth, lastMonth) },
    { part: 'day', label: '日', values: range(firstDay, lastDay) },
  ] as const;
});

function dateOptionId(part: DatePart, value: number) {
  return `date-${part}-${value}`;
}

function scrollOffset(part: DatePart, values: number[]) {
  const index = Math.max(0, values.indexOf(date.value[part]) - 2);
  return index * rowHeight;
}

function selectPart(part: DatePart, value: number) {
  date.value = clampDate({ ...date.value, [part]: value });
}

function movePart(event: KeyboardEvent, part: DatePart, values: number[]) {
  // #ifdef H5
  if (event.key !== 'ArrowUp' && event.key !== 'ArrowDown') return;
  event.preventDefault();
  const current = values.indexOf(date.value[part]);
  const next = values[current + (event.key === 'ArrowUp' ? -1 : 1)];
  if (next === undefined) return;
  selectPart(part, next);
  void nextTick(() => document.getElementById(dateOptionId(part, date.value[part]))?.focus({ preventScroll: true }));
  // #endif
}
</script>

<style scoped>
.date-sheet-body {
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
}
.date-columns {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16rpx;
}
.date-column {
  min-width: 0;
  padding: 12rpx;
  border-radius: 24rpx;
  background: #f6f5fa;
  text-align: center;
}
.date-column-label {
  display: block;
  padding: 8rpx 0 12rpx;
  color: #666377;
  font-size: 24rpx;
  line-height: 36rpx;
}
.date-options {
  height: min(320rpx, 40vh);
  overscroll-behavior: contain;
}
.date-option {
  display: flex;
  width: 100%;
  height: 64rpx;
  align-items: center;
  justify-content: center;
  padding: 0;
  border-radius: 16rpx;
  background: transparent;
  color: #303030;
  font-size: 28rpx;
  line-height: 1;
}
.date-option.is-selected {
  background: #ebe8ff;
  color: var(--remit-accent, #5e51f1);
  font-weight: 600;
}
.date-confirm {
  display: flex;
  width: 100%;
  min-height: 92rpx;
  align-items: center;
  justify-content: center;
  margin-top: 24rpx;
  border-radius: 28rpx;
  background: var(--remit-accent, #5e51f1);
  color: #fff;
  font-size: 30rpx;
  line-height: 1.4;
}
.date-option::after,
.date-confirm::after {
  border: 0;
}
</style>
