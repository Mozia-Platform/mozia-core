// G13 two-client realtime acceptance (from REL-09). Core and Reverb on 127.0.0.1.
// Usage: node g13-realtime-acceptance.cjs <fixture.json>   env: BASE, WS_PORT, REVERB_KEY, PUSHER_JS, REVOKE_CMD, EVENTS_OUT
const { execSync } = require('child_process');
const fs = require('fs');
const Pusher = require(process.env.PUSHER_JS);
const SETTLE_MS = Number(process.env.SETTLE_MS || 6000);
const fx = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const BASE = process.env.BASE, APP = fx.app_id;
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok }); console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  -- ' + detail : ''}`); };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function api(path, { method = 'GET', token, key, conn, body } = {}) {
  const headers = { Accept: 'application/json', 'Content-Type': 'application/json' };
  if (token) headers['X-Mozia-Session-Token'] = token;
  if (key) headers['X-Mozia-App-Key'] = key;
  if (conn) headers['X-Connection-Id'] = conn;
  const res = await fetch(`${BASE}/api/apps/${APP}${path}`, { method, headers, body: body ? JSON.stringify(body) : undefined });
  let json = null;
  try { json = await res.json(); } catch { json = null; }
  return { status: res.status, json };
}

function client(name, token) {
  const conn = `${name}-${Math.random().toString(16).slice(2)}`;
  const events = [];
  const pusher = new Pusher(process.env.REVERB_KEY, {
    wsHost: '127.0.0.1', wsPort: Number(process.env.WS_PORT), forceTLS: false, enabledTransports: ['ws'], cluster: 'mt1', disableStats: true,
    authorizer: (channel) => ({
      authorize: async (socketId, cb) => {
        const r = await api('/broadcasting/auth', { method: 'POST', token, conn, body: { socket_id: socketId, channel_name: channel.name } });
        if (r.status === 200) cb(null, r.json);
        else cb(new Error(`auth ${r.status}`), null);
      },
    }),
  });
  pusher.bind_global((event, data) => { if (!event.startsWith('pusher')) events.push({ event, data }); });
  const join = (channelName) => new Promise((resolve) => {
    const ch = pusher.subscribe(channelName);
    ch.bind('pusher:subscription_succeeded', () => resolve('ok'));
    ch.bind('pusher:subscription_error', (e) => resolve(`error ${e?.status ?? ''}`.trim()));
    setTimeout(() => resolve('timeout'), 8000);
  });
  return { name, token, conn, events, pusher, join };
}

const labels = (c) => c.events.filter((e) => e.event === 'record.created').map((e) => e.data.record.data.label).sort();

(async () => {
  const A = client('ann', fx.tokens.ann), B = client('bob', fx.tokens.bob);
  await Promise.all([A, B].map((c) => new Promise((r) => { c.pusher.connection.bind('connected', r); })));

  // 1. Authorized subscription, two simultaneous clients.
  const sa = await api('/realtime/subscribe', { method: 'POST', token: A.token, conn: A.conn, body: { collection: 'notes' } });
  const sb = await api('/realtime/subscribe', { method: 'POST', token: B.token, conn: B.conn, body: { collection: 'notes' } });
  check('ann subscribes to notes (201)', sa.status === 201, `HTTP ${sa.status}`);
  check('bob subscribes to notes (201)', sb.status === 201, `HTTP ${sb.status}`);
  check('channels differ per subscriber', sa.json?.data?.channel !== sb.json?.data?.channel);
  const ja = await A.join(sa.json.data.channel), jb = await B.join(sb.json.data.channel);
  check('ann socket joins her channel', ja === 'ok', ja);
  check('bob socket joins his channel', jb === 'ok', jb);

  // 2. Unauthorized subscription denial.
  const sv = await api('/realtime/subscribe', { method: 'POST', token: B.token, conn: B.conn, body: { collection: 'vault' } });
  check('bob refused on unreadable collection (404, same as missing)', sv.status === 404, `HTTP ${sv.status}`);
  const steal = await api('/broadcasting/auth', { method: 'POST', token: B.token, conn: B.conn, body: { socket_id: '1234.5678', channel_name: sa.json.data.channel } });
  check("bob refused auth for ann's channel (403)", steal.status === 403, `HTTP ${steal.status}`);
  const C = client('mallory', fx.tokens.bob);
  await new Promise((r) => C.pusher.connection.bind('connected', r));
  const jc = await C.join(sa.json.data.channel);
  check("a third socket cannot join ann's channel", jc !== 'ok', jc);
  const anon = await api('/realtime/subscribe', { method: 'POST', conn: 'anon', body: { collection: 'notes' } });
  check('no credentials refused (401)', anon.status === 401, `HTTP ${anon.status}`);

  // 3. Delivery and record ACL: a third party (master key) writes.
  const mk = fx.master_key;
  const w = async (label, acl) => (await api(`/collections/${fx.notes}/records`, { method: 'POST', key: mk, body: { data: { label, secret: `s-${label}` }, ...(acl ? { acl } : {}) } })).status;
  const codes = [
    await w('public', { read: { public: true } }),
    await w('ann-only', { read: { app_users: [fx.ann_id] } }),
    await w('bob-only', { read: { app_users: [fx.bob_id] } }),
    await w('hidden-secret-for-ann', { read: { public: true }, field_access: { hidden_fields: { app_users: { [String(fx.ann_id)]: ['secret'] } } } }),
  ];
  check('third-party writes succeed (201 x4)', codes.every((c) => c === 201), codes.join(','));
  await sleep(SETTLE_MS);
  check('ann receives public, ann-only, hidden-secret (not bob-only)', JSON.stringify(labels(A)) === JSON.stringify(['ann-only', 'hidden-secret-for-ann', 'public']), labels(A).join(','));
  check('bob receives public, bob-only, hidden-secret (not ann-only)', JSON.stringify(labels(B)) === JSON.stringify(['bob-only', 'hidden-secret-for-ann', 'public']), labels(B).join(','));
  const hidA = A.events.find((e) => e.data?.record?.data?.label === 'hidden-secret-for-ann');
  const hidB = B.events.find((e) => e.data?.record?.data?.label === 'hidden-secret-for-ann');
  check("field redaction: ann's copy has no 'secret'", hidA && !('secret' in hidA.data.record.data), JSON.stringify(hidA?.data?.record?.data));
  check("field redaction: bob's copy keeps 'secret'", hidB && hidB.data.record.data.secret === 's-hidden-secret-for-ann');
  check('mallory socket received nothing', C.events.length === 0, String(C.events.length));

  // 4. Revocation between delivery jobs: ann's session is revoked, then another write.
  execSync(process.env.REVOKE_CMD, { stdio: 'inherit' });
  const before = { a: A.events.length, b: B.events.length };
  check('write after revocation succeeds', (await w('after-revoke', { read: { public: true } })) === 201);
  await sleep(SETTLE_MS);
  check('ann receives nothing after her session is revoked', A.events.length === before.a, `${A.events.length - before.a} new`);
  check('bob still receives after ann is revoked', B.events.length === before.b + 1, `${B.events.length - before.b} new`);
  const reauth = await api('/broadcasting/auth', { method: 'POST', token: A.token, conn: A.conn, body: { socket_id: '1234.5678', channel_name: sa.json.data.channel } });
  check('revoked ann cannot re-authorize her channel', reauth.status === 401 || reauth.status === 403, `HTTP ${reauth.status}`);

  for (const c of [A, B, C]) c.pusher.disconnect();
  fs.writeFileSync(process.env.EVENTS_OUT, JSON.stringify({ ann: A.events, bob: B.events, mallory: C.events }, null, 2));
  const failed = results.filter((r) => !r.ok).length;
  console.log(`\n${results.length - failed}/${results.length} checks passed`);
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error('ERROR', e); process.exit(2); });
