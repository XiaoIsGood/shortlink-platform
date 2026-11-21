import { api as encryptedApi, ApiError } from '@/service/shortlink-crypto';

export { ApiError };

/** 统一通知工作台撤销过期身份，传输层仍负责全部加解密与幂等。 */
export async function api<T>(action: string, data: object = {}): Promise<T> {
  try {
    return await encryptedApi<T>(action, data);
  } catch (error) {
    if (error instanceof ApiError && error.status === 401 && !['auth/login', 'auth/me'].includes(action)) {
      window.dispatchEvent(new Event('shortlink:unauthorized'));
    }
    throw error;
  }
}
