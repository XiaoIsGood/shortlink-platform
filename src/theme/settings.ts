import type { GlobalThemeOverrides } from 'naive-ui';
/** 短链工作台主题：沿用当前平台青绿品牌与 Soybean 的 Naive UI 基础。 */
export const themeSettings: GlobalThemeOverrides = {
  common: {
    primaryColor: '#087f72',
    primaryColorHover: '#0b9383',
    primaryColorPressed: '#066b60',
    borderRadius: '9px',
    fontFamily: '-apple-system, BlinkMacSystemFont, "Segoe UI", "Microsoft YaHei", sans-serif',
    textColorBase: '#17243a',
    bodyColor: '#f5f7fa',
    cardColor: '#ffffff'
  },
  Button: { fontWeight: '550' },
  Drawer: { titleFontSize: '20px' },
  DataTable: { thColor: '#f8fafc', tdColorHover: '#f5faf8', borderColor: '#edf0f4' }
};
