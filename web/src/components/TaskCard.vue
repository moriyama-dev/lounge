<template>
  <!-- to があると押せるカードになる（お客さんのプロジェクトの画面） -->
  <component :is="to ? 'router-link' : 'div'" :to="to || undefined"
    class="bg-white rounded-xl shadow px-5 py-4 flex justify-between items-center" :class="to ? 'hover:shadow-md transition' : ''">
    <div>
      <div class="font-medium text-gray-800">{{ task.title }}</div>
      <div v-if="task.projectName" class="text-sm text-gray-400">{{ task.projectName }}</div>
      <div v-if="task.due_date" class="text-xs text-gray-400 mt-1">{{ t("common.due") }}: {{ task.due_date }}</div>
    </div>
    <div class="flex items-center gap-2">
      <StatusBadge :status="task.type" />
      <StatusBadge :status="task.status" />
    </div>
  </component>
</template>

<script setup>
import { useI18n } from "vue-i18n"
import StatusBadge from "./StatusBadge.vue"

const { t } = useI18n()
defineProps({ task: { type: Object, required: true }, to: { type: String, default: null } })
</script>
