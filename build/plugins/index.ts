import type { PluginOption } from 'vite';
import vue from '@vitejs/plugin-vue';
import unocss from 'unocss/vite';
import { setupHtmlPlugin } from './html';
/** 使用模板原 Vue/UnoCSS 构建基础；业务路由与组件采用显式声明。 */
export function setupVitePlugins(_env: Env.ImportMeta, buildTime: string): PluginOption[] {
  return [vue(), unocss(), setupHtmlPlugin(buildTime)];
}
