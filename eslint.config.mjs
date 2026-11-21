import { defineConfig } from '@soybeanjs/eslint-config-vue';

export default defineConfig(
  {
    overrides: {
      'vue/component-name-in-template-casing': [
        'warn',
        'PascalCase',
        {
          registeredComponentsOnly: false,
          ignores: ['/^icon-/']
        }
      ]
    }
  },
  {
    ignores: ['work/**', 'server/vendor/**', 'public/qr/qrcode-2.0.4.js', 'public/qr/qrcode-utf8-2.0.4.js']
  }
);
