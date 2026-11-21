<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import { NButton, NSelect, NAlert, useMessage } from 'naive-ui';
import Icon from './Icon.vue';
import { errorText } from './types';

const props = defineProps<{ text: string; code: string }>();
const canvasHost = ref<HTMLDivElement>();
const size = ref(2048);
const error = ref('');
const downloading = ref(false);
const message = useMessage();
interface QrResult {
  canvas: HTMLCanvasElement;
  svg: string;
  size: number;
  text: string;
}
declare global {
  interface Window {
    MZQRCode?: {
      render: (text: string, options: { size: number; level: string }) => QrResult;
      downloadPng: (result: QrResult, filename: string, isCurrent: () => boolean) => Promise<boolean>;
      downloadSvg: (result: QrResult, filename: string) => void;
    };
  }
}
const current = ref<QrResult | null>(null);
let version = 0;
async function draw() {
  version += 1;
  current.value = null;
  error.value = '';
  await nextTick();
  canvasHost.value?.replaceChildren();
  if (!props.text) return;
  try {
    if (!window.MZQRCode) throw new Error('二维码组件尚未加载，请刷新页面重试。');
    current.value = window.MZQRCode.render(props.text, { size: size.value, level: 'M' });
    current.value.canvas.setAttribute('role', 'img');
    current.value.canvas.setAttribute('aria-label', `短链 ${props.code} 的二维码`);
    canvasHost.value?.append(current.value.canvas);
  } catch (e) {
    error.value = errorText(e);
  }
}
watch(() => [props.text, size.value], draw, { immediate: true, flush: 'post' });
async function downloadPng() {
  if (!current.value || !window.MZQRCode) return;
  const result = current.value;
  const started = version;
  downloading.value = true;
  try {
    await window.MZQRCode.downloadPng(
      result,
      `短链-${props.code}-${size.value}.png`,
      () => current.value === result && started === version
    );
  } catch (e) {
    message.error(errorText(e));
  } finally {
    downloading.value = false;
  }
}
function downloadSvg() {
  if (current.value) window.MZQRCode?.downloadSvg(current.value, `短链-${props.code}.svg`);
}
</script>

<template>
  <section class="qr-panel">
    <div class="section-head">
      <div>
        <span class="qr-eyebrow">SCAN & SHARE</span>
        <h3>扫码，打开这条短链</h3>
      </div>
      <span class="soft-label">高清</span>
    </div>
    <NAlert v-if="error" type="error" :show-icon="false">{{ error }}</NAlert>
    <div class="qr-card-frame"><div ref="canvasHost" class="qr-preview"></div></div>
    <p class="qr-code-label">{{ code }}</p>
    <p class="qr-caption">{{ size }} × {{ size }} 像素 · 清晰分享，轻松保存</p>
    <div class="qr-size-row">
      <span>下载尺寸</span>
      <NSelect
        v-model:value="size"
        aria-label="二维码下载尺寸"
        :options="[1024, 2048, 4096].map(value => ({ label: `${value} × ${value}`, value }))"
      />
    </div>
    <div class="qr-download-row">
      <NButton type="primary" :disabled="!current" :loading="downloading" @click="downloadPng">
        <template #icon><Icon name="download" :size="16" /></template>
        下载高清 PNG
      </NButton>
      <NButton :disabled="!current" @click="downloadSvg">下载 SVG</NButton>
    </div>
  </section>
</template>
