import { reactive } from 'vue';
import { api } from './api';
import type { PlatformUser } from './types';

export const session = reactive<{ user: PlatformUser | null; initialized: boolean }>({
  user: null,
  initialized: false
});
let initialization: Promise<void> | null = null;
export function initializeSession() {
  if (session.initialized) return Promise.resolve();
  initialization ||= api<{ user: PlatformUser }>('auth/me')
    .then(data => {
      session.user = data.user;
    })
    .catch(() => {
      session.user = null;
    })
    .finally(() => {
      session.initialized = true;
      initialization = null;
    });
  return initialization;
}
export async function signIn(username: string, password: string) {
  const data = await api<{ user: PlatformUser }>('auth/login', { username, password });
  session.user = data.user;
  session.initialized = true;
}
export async function signOut() {
  await api('auth/logout');
  session.user = null;
  session.initialized = true;
}
export function clearSession() {
  session.user = null;
  session.initialized = true;
}
