import process from 'node:process';
import { defineConfig, loadEnv } from 'vite-plus';
import { fmt, lint } from '@soybeanjs/oxc-config';
import { getBuildTime } from './build/config/time';
import { setupVitePlugins } from './build/plugins';

export default defineConfig(configEnv => {
  const viteEnv = loadEnv(configEnv.mode, process.cwd()) as unknown as Env.ImportMeta;

  const buildTime = getBuildTime();

  return {
    base: viteEnv.VITE_BASE_URL,
    staged: {
      '*': 'vp check --fix'
    },
    lint: {
      ...lint,
      ignorePatterns: ['public/qr/qrcode-2.0.4.js', 'public/qr/qrcode-utf8-2.0.4.js']
    },
    fmt: {
      ...fmt,
      ignorePatterns: [
        'public/qr/qrcode-2.0.4.js',
        'public/qr/qrcode-utf8-2.0.4.js',
        'CHANGELOG.md',
        'src/typings/components.d.ts',
        'src/typings/elegant-router.d.ts',
        'src/router/elegant'
      ]
    },
    resolve: {
      tsconfigPaths: true
    },
    plugins: setupVitePlugins(viteEnv, buildTime),
    define: {
      BUILD_TIME: JSON.stringify(buildTime)
    },
    server: {
      host: '127.0.0.1',
      port: 5173,
      open: false,
      proxy: { '/api': { target: 'http://127.0.0.1:18860', changeOrigin: false } }
    },
    preview: {
      port: 9725
    },
    build: {
      reportCompressedSize: false,
      sourcemap: viteEnv.VITE_SOURCE_MAP === 'Y',
      commonjsOptions: {
        ignoreTryCatch: false
      }
    }
  };
});
