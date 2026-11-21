// 仅对已启动的本地隔离服务运行，身份从不入库的本地测试文件读取，不输出秘密。
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { CompactEncrypt, compactDecrypt, exportJWK, generateKeyPair, importJWK } from 'jose';

const base = process.env.SHORTLINK_TEST_URL || 'http://127.0.0.1:18860';
assert(/^http:\/\/127\.0\.0\.1:\d+$/.test(base), '此测试仅允许本机隔离服务');
const identity = JSON.parse(await readFile(new URL('../../work/local-test-identity.json', import.meta.url), 'utf8'));
const jar = new Map();
const pair = await generateKeyPair('RSA-OAEP-256', { modulusLength: 2048, extractable: true });
const responseKey = { kid: crypto.randomUUID().replaceAll('-', ''), jwk: await exportJWK(pair.publicKey) };
const fetchLocal = async (path, options = {}) => {
  const headers = new Headers(options.headers);
  headers.set('Origin', base);
  headers.set('Cookie', [...jar].map(([key, value]) => `${key}=${value}`).join('; '));
  const response = await fetch(base + path, { ...options, headers });
  for (const cookie of response.headers.getSetCookie()) {
    const [nameValue] = cookie.split(';');
    const [name, ...value] = nameValue.split('=');
    jar.set(name, value.join('='));
  }
  return response;
};
const discover = async () => {
  const response = await fetchLocal('/api/bootstrap');
  assert.equal(response.status, 200);
  return response.json();
};
let bootstrap = await discover();
const createRequest = async (action, data = {}, overrides = {}) => {
  const now = bootstrap.serverTime;
  const request = {
    v: 1,
    project: bootstrap.project,
    env: bootstrap.env,
    method: 'POST',
    target: `/api/${action}`,
    issuedAt: now,
    expiresAt: now + 60,
    requestId: crypto.randomUUID().replaceAll('-', ''),
    operationId: crypto.randomUUID().replaceAll('-', ''),
    sessionBinding: bootstrap.sessionBinding,
    csrfToken: bootstrap.csrfToken,
    responseKey,
    data,
    ...overrides
  };
  const key = await importJWK(bootstrap.jwk, 'RSA-OAEP-256');
  const compact = await new CompactEncrypt(new TextEncoder().encode(JSON.stringify(request)))
    .setProtectedHeader({ alg: 'RSA-OAEP-256', enc: 'A256GCM', typ: 'h5-request+jwe', kid: bootstrap.kid })
    .encrypt(key);
  return { request, compact };
};
const call = async (action, prepared) => {
  const response = await fetchLocal(`/api/${action}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/jose' },
    body: prepared.compact
  });
  assert(response.headers.get('Content-Type').startsWith('application/jose'));
  const decrypted = await compactDecrypt(await response.text(), pair.privateKey, {
    keyManagementAlgorithms: ['RSA-OAEP-256'],
    contentEncryptionAlgorithms: ['A256GCM']
  });
  const envelope = JSON.parse(new TextDecoder().decode(decrypted.plaintext));
  assert.equal(envelope.requestId, prepared.request.requestId);
  assert.equal(envelope.status, response.status);
  assert.equal(envelope.project, bootstrap.project);
  assert.equal(envelope.env, bootstrap.env);
  assert.equal(decrypted.protectedHeader.typ, 'h5-response+jwe');
  return { status: response.status, body: envelope.body };
};
const plain = await fetchLocal('/api/auth/login', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: '{}'
});
assert.equal(plain.status, 415);
const badLogin = await call(
  'auth/login',
  await createRequest('auth/login', { username: identity.username, password: 'invalid-synthetic-password' })
);
assert.equal(badLogin.status, 401);
assert.equal(badLogin.body.code, 'LOGIN_FAILED');
const login = await call('auth/login', await createRequest('auth/login', identity));
assert.equal(login.body.code, '0000');
bootstrap = await discover();
const me = await createRequest('auth/me');
assert.equal((await call('auth/me', me)).body.data.user.role, 'admin');
assert.equal((await call('auth/me', me)).body.code, 'REPLAYED_REQUEST');
const operationId = crypto.randomUUID().replaceAll('-', '');
const list = await call('links/list', await createRequest('links/list', { page: 1, pageSize: 10 }, { operationId }));
assert.equal(list.body.code, '0000');
const again = await call('links/list', await createRequest('links/list', { pageSize: 10, page: 1 }, { operationId }));
assert.deepEqual(again.body.data, list.body.data);
const mutationOperationId = crypto.randomUUID().replaceAll('-', '');
const input = {
  mode: 'custom',
  code: `cryptotest-${crypto.randomUUID().slice(0, 8)}`,
  title: '加密传输隔离测试',
  targetUrl: 'https://example.com/transport-validation'
};
const created = await call(
  'links/create',
  await createRequest('links/create', input, { operationId: mutationOperationId })
);
assert.equal(created.body.code, '0000');
const repeated = await call(
  'links/create',
  await createRequest('links/create', input, { operationId: mutationOperationId })
);
assert.equal(repeated.body.data.id, created.body.data.id);
const conflict = await call(
  'links/create',
  await createRequest('links/create', { ...input, title: '不同内容' }, { operationId: mutationOperationId })
);
assert.equal(conflict.body.code, 'OPERATION_CONFLICT');
const exportResult = await call('links/export', await createRequest('links/export', { search: input.code }));
assert.equal(exportResult.body.code, '0000');
const exportedFile = await fetchLocal(`/api/download?token=${exportResult.body.data.downloadToken}`);
assert.equal(exportedFile.status, 200);
const exportedBytes = new Uint8Array(await exportedFile.arrayBuffer());
assert.deepEqual(exportedBytes.slice(0, 2), [0x50, 0x4b]);
const secondDownload = await fetchLocal(`/api/download?token=${exportResult.body.data.downloadToken}`);
assert.equal(secondDownload.status, 404);
const archived = await call(
  'links/delete',
  await createRequest('links/delete', { id: created.body.data.id, password: identity.password })
);
assert.equal(archived.body.code, '0000');
const crossTarget = await call('auth/me', await createRequest('auth/me', {}, { target: '/api/users/list' }));
assert.equal(crossTarget.body.code, 'INVALID_AUDIENCE');
const badCsrf = await call('auth/me', await createRequest('auth/me', {}, { csrfToken: '0'.repeat(64) }));
assert.equal(badCsrf.body.code, 'SESSION_CHANGED');
const logout = await call('auth/logout', await createRequest('auth/logout'));
assert.equal(logout.body.code, '0000');
bootstrap = await discover();
const denied = await call('auth/me', await createRequest('auth/me'));
assert.equal(denied.status, 401);
console.log(
  JSON.stringify({
    browserCompatibleJose: true,
    phpRoundTrip: true,
    plaintextRejected: true,
    businessErrorEncrypted: true,
    sessionCookie: true,
    replayRejected: true,
    idempotency: true,
    mutationIdempotency: true,
    mutationConflictRejected: true,
    oneTimeXlsxDownload: true,
    targetBinding: true,
    csrfBinding: true,
    logoutRevokes: true
  })
);
