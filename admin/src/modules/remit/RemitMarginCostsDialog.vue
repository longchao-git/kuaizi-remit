<template>
  <el-dialog :model-value="true" title="渠道试算成本" width="min(500px, 94vw)" :before-close="close"
    :close-on-click-modal="false" :close-on-press-escape="!saving">
    <el-form label-position="top" @submit.prevent="save">
      <el-form-item label="付款渠道">
        <el-select v-model="method" :disabled="loading || saving" @change="load">
          <el-option v-for="channel in channels" :key="channel.value" :value="channel.value" :label="channel.label" />
        </el-select>
      </el-form-item>
      <p v-if="loading" role="status">正在读取试算参数</p>
      <template v-else-if="!loadFailed">
        <el-form-item label="单笔固定成本（EUR）">
          <el-input-number v-model="fixed" :min="0" :max="999999999" :precision="2" :step="0.01" :disabled="saving" />
        </el-form-item>
        <el-form-item label="按汇款本金计费（%）">
          <el-input-number v-model="rate" :min="0" :max="100" :precision="2" :step="0.01" :disabled="saving" />
        </el-form-item>
        <el-form-item label="单笔毛利红线（EUR）">
          <el-input-number v-model="minimum" :min="-999999999" :max="999999999" :precision="2" :step="0.01" :disabled="saving" />
        </el-form-item>
      </template>
      <el-alert v-if="error" :title="error" type="error" :closable="false" />
      <el-button v-if="loadFailed" @click="load">重试</el-button>
      <el-button type="primary" native-type="submit" :loading="saving"
        :disabled="loading || loadFailed || fixed == null || rate == null || minimum == null">保存试算参数</el-button>
    </el-form>
  </el-dialog>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ElMessage } from 'element-plus'
import { get, put } from '@/request/http'
import { getErrorMessage } from '@/utils/error'

interface Costs {
  fixed_cost_minor: number
  cost_basis_points: number
  minimum_margin_minor: number
}

const emit = defineEmits<{ close: [] }>()
const channels = [
  { value: 'sepa', label: 'SEPA' },
  { value: 'applePay', label: 'Apple Pay' },
  { value: 'card', label: '银行卡' },
  { value: 'ideal', label: 'iDEAL' },
]
const method = ref('sepa')
const fixed = ref<number>()
const rate = ref<number>()
const minimum = ref<number>()
const loading = ref(true)
const saving = ref(false)
const loadFailed = ref(false)
const error = ref('')
const url = () => `/admin/remittance/margin-preview/costs/${method.value}`

async function load() {
  loading.value = true
  loadFailed.value = false
  error.value = ''
  try {
    const { settings } = await get<{ settings: Costs | null }>(url())
    fixed.value = settings ? settings.fixed_cost_minor / 100 : undefined
    rate.value = settings ? settings.cost_basis_points / 100 : undefined
    minimum.value = settings ? settings.minimum_margin_minor / 100 : undefined
  } catch (reason) {
    loadFailed.value = true
    error.value = getErrorMessage(reason, '读取试算参数失败')
  } finally {
    loading.value = false
  }
}

function close() {
  if (!saving.value) emit('close')
}

async function save() {
  if (loading.value || saving.value || loadFailed.value || fixed.value == null || rate.value == null || minimum.value == null) return
  saving.value = true
  error.value = ''
  try {
    await put(url(), {
      fixed_cost_minor: Math.round(fixed.value * 100),
      cost_basis_points: Math.round(rate.value * 100),
      minimum_margin_minor: Math.round(minimum.value * 100)
    })
    ElMessage.success('已保存当前渠道的试算参数')
  } catch (reason) {
    error.value = getErrorMessage(reason, '保存试算参数失败')
  } finally {
    saving.value = false
  }
}

onMounted(() => void load())
</script>
