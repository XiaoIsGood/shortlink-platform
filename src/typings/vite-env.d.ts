declare namespace Env {
  interface ImportMeta extends ImportMetaEnv {
    readonly VITE_BASE_URL: string;
    readonly VITE_SOURCE_MAP?: 'Y' | 'N';
    readonly VITE_APP_TITLE: string;
  }
}
interface ImportMeta {
  readonly env: Env.ImportMeta;
}
