<script setup lang="ts">
import { NConfigProvider, NDialogProvider, NMessageProvider, zhCN, dateZhCN } from 'naive-ui';
import { themeSettings } from './theme/settings';
</script>

<template>
  <NConfigProvider :locale="zhCN" :date-locale="dateZhCN" :theme-overrides="themeSettings">
    <NDialogProvider>
      <NMessageProvider><RouterView /></NMessageProvider>
    </NDialogProvider>
  </NConfigProvider>
</template>
