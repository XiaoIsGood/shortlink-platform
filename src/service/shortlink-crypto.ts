import { CompactEncrypt, compactDecrypt, exportJWK, generateKeyPair, importJWK } from 'jose';
import type { JWK } from 'jose';

interface Bootstrap {
  protocol: 'encrypted-json-v1';
  version: 1;
  project: string;
  env: string;
  kid: string;
  jwk: JWK;
  serverTime: number;
  expiresAt: number;
  requestLifetime: number;
  sessionBinding: string;
  csrfToken: string;
}

interface BusinessBody<T> {
  code: string;
  message: string;
  data: T;
}

interface ResponseEnvelope<T> {
  v: number;
  project: string;
  env: string;
  requestId: string;
  status: number;
  issuedAt: number;
  expiresAt: number;
  body: BusinessBody<T>;
}

/** 密钥与 CSRF 仅驻留内存，HttpOnly Cookie 由浏览器管理。 */
export class ApiError extends Error {
  readonly code: string;
  readonly status: number;
  readonly operationId?: string;

  constructor(code: string, message: string, status = 0, operationId?: string) {
    super(message);
    this.name = 'ApiError';
    this.code = code;
    this.status = status;
    this.operationId = operationId;
  }
}

type RsaPair = Awaited<ReturnType<typeof generateKeyPair>>;
let bootstrapPromise: Promise<Bootstrap> | null = null;
let bootstrapExpiresAt = 0;
let timeOffset = 0;
let responsePair: Promise<{ pair: RsaPair; jwk: JWK; kid: string }> | null = null;

const randomId = () => crypto.randomUUID().replaceAll('-', '');
const seconds = () => Math.floor(Date.now() / 1000) + timeOffset;

export function resetTransport() {
  bootstrapPromise = null;
  bootstrapExpiresAt = 0;
  responsePair = null;
}

async function discover(): Promise<Bootstrap> {
  if (!crypto?.subtle)
    throw new ApiError('SECURE_CONTEXT_REQUIRED', '当前环境无法建立安全连接，请使用 HTTPS 或本机预览。');
  if (bootstrapPromise && bootstrapExpiresAt > seconds() + 10) return bootstrapPromise;
  if (bootstrapPromise && bootstrapExpiresAt === 0) return bootstrapPromise;
  bootstrapExpiresAt = 0;
  bootstrapPromise = (async () => {
    const response = await fetch('/api/bootstrap', {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { Accept: 'application/json' }
    });
    if (!response.ok) throw new ApiError('BOOTSTRAP_FAILED', '无法建立安全连接，请稍后刷新重试。', response.status);
    const config = (await response.json()) as Bootstrap;
    if (
      config.protocol !== 'encrypted-json-v1' ||
      config.version !== 1 ||
      config.project !== 'shortlink-platform' ||
      !config.env ||
      !config.kid ||
      config.jwk?.kty !== 'RSA' ||
      !Number.isInteger(config.serverTime) ||
      !Number.isInteger(config.expiresAt) ||
      !config.sessionBinding ||
      !config.csrfToken
    ) {
      throw new ApiError('INVALID_BOOTSTRAP', '服务端安全配置无效，请联系管理员。');
    }
    timeOffset = config.serverTime - Math.floor(Date.now() / 1000);
    bootstrapExpiresAt = Math.min(config.expiresAt, config.serverTime + 300);
    return config;
  })().catch(error => {
    bootstrapPromise = null;
    bootstrapExpiresAt = 0;
    throw error;
  });
  return bootstrapPromise;
}

function getResponsePair() {
  responsePair ??= generateKeyPair('RSA-OAEP-256', { modulusLength: 2048, extractable: true }).then(async pair => ({
    pair,
    jwk: await exportJWK(pair.publicKey),
    kid: randomId()
  }));
  return responsePair;
}

/** 单次传输不自动重试。调用方可保留 operationId 查询网络结果未知的操作。 */
export async function api<T>(action: string, data: object = {}, options: { operationId?: string } = {}): Promise<T> {
  if (!/^[a-z][a-z0-9-]*(?:\/[a-z][a-z0-9-]*)*$/.test(action)) throw new ApiError('INVALID_ACTION', '接口名称无效。');
  const operationId = options.operationId || randomId();
  const requestId = randomId();
  try {
    const config = await discover();
    const responseKey = await getResponsePair();
    const publicKey = await importJWK(config.jwk, 'RSA-OAEP-256');
    const issuedAt = seconds();
    const target = `/api/${action}`;
    const payload = new TextEncoder().encode(
      JSON.stringify({
        v: 1,
        project: config.project,
        env: config.env,
        method: 'POST',
        target,
        issuedAt,
        expiresAt: issuedAt + 60,
        requestId,
        operationId,
        sessionBinding: config.sessionBinding,
        csrfToken: config.csrfToken,
        responseKey: { kid: responseKey.kid, jwk: responseKey.jwk },
        data
      })
    );
    if (payload.length > 65536) throw new ApiError('REQUEST_TOO_LARGE', '提交内容过大，请缩减后重试。');
    const compact = await new CompactEncrypt(payload)
      .setProtectedHeader({ alg: 'RSA-OAEP-256', enc: 'A256GCM', typ: 'h5-request+jwe', kid: config.kid })
      .encrypt(publicKey);
    const response = await fetch(target, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'Content-Type': 'application/jose', Accept: 'application/jose' },
      body: compact
    });
    if (!response.headers.get('Content-Type')?.toLowerCase().startsWith('application/jose')) {
      if ([400, 401, 403, 413, 429].includes(response.status)) resetTransport();
      throw new ApiError(
        'SECURE_RESPONSE_REQUIRED',
        response.status === 429 ? '操作过于频繁，请稍后再试。' : '安全连接已失效，请刷新页面并查询上次操作结果。',
        response.status,
        operationId
      );
    }
    const text = await response.text();
    if (text.length > 2097152) throw new ApiError('INVALID_RESPONSE', '服务端响应过大。', response.status, operationId);
    const decrypted = await compactDecrypt(text, responseKey.pair.privateKey, {
      keyManagementAlgorithms: ['RSA-OAEP-256'],
      contentEncryptionAlgorithms: ['A256GCM']
    });
    if (decrypted.protectedHeader.typ !== 'h5-response+jwe' || decrypted.protectedHeader.kid !== responseKey.kid)
      throw new ApiError('INVALID_RESPONSE', '响应密钥或类型不匹配。', response.status, operationId);
    const result = JSON.parse(new TextDecoder().decode(decrypted.plaintext)) as ResponseEnvelope<T>;
    if (
      result.v !== 1 ||
      result.project !== config.project ||
      result.env !== config.env ||
      result.requestId !== requestId ||
      result.status !== response.status ||
      !Number.isInteger(result.issuedAt) ||
      !Number.isInteger(result.expiresAt) ||
      result.issuedAt > seconds() + 10 ||
      result.expiresAt < seconds() - 10 ||
      result.expiresAt <= result.issuedAt ||
      result.expiresAt - result.issuedAt > 60 ||
      !result.body ||
      typeof result.body.code !== 'string'
    ) {
      throw new ApiError('INVALID_RESPONSE', '响应校验失败，请刷新页面并查询操作结果。', response.status, operationId);
    }
    if (result.body.code !== '0000' || !response.ok) {
      if (response.status === 401) resetTransport();
      throw new ApiError(
        result.body.code,
        result.body.message || '操作失败，请稍后重试。',
        response.status,
        operationId
      );
    }
    if (['auth/login', 'auth/logout', 'auth/password'].includes(action)) resetTransport();
    return result.body.data;
  } catch (error) {
    if (error instanceof ApiError) throw error;
    throw new ApiError('NETWORK_OR_CRYPTO_ERROR', '请求结果未确认，请先刷新查询，避免重复提交。', 0, operationId);
  }
}
