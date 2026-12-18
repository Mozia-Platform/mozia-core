// Mozia OSS Functions Runtime — Deno sandbox bootstrap (Core 1.6.0).
//
// Runs INSIDE the isolated sandbox. The host (DenoSubprocessProvider / GvisorContainerProvider via
// BrokerSession) runs:
//   deno run --deny-net --deny-read --deny-write --deny-env --deny-run --deny-ffi --deny-sys \
//            _mozia_bootstrap.js ./<entrypoint>
// and speaks a line-delimited protocol over stdio:
//   host -> sandbox (STDIN, line 1):   { input, env, secrets, context: { correlationId, depth, mozia } }
//   sandbox -> host (STDOUT):          <RPC>{"id",op,args}            a Core broker call (context.mozia.*)
//   host -> sandbox (STDIN):           <RPC>{"id",ok,data|error}      its reply
//   sandbox -> host (STDOUT):          <RESULT>{ ok, result|error }   the single final frame
//   sandbox -> host (STDERR):          anything                       captured as logs
//
// Contract:
//  - Secrets/input arrive on stdin (line 1), NEVER on argv or the process environment.
//  - The user module's default export (or named `handler`) is called: handler(input, context).
//  - context = { env, secrets, correlationId, depth, mozia }. `mozia` exposes record access to the
//    owning app THROUGH THE HOST BROKER (no network) when the function was granted Core access;
//    otherwise each call rejects with FUNCTIONS_CORE_ACCESS_DISABLED.
//  - console.* is redirected to STDERR = logs. The host redacts secrets from captured logs.
//  - Uncaught errors are framed as an error result; the process still exits 0 so the host tells a
//    function-level failure (reported) from an isolation fault (non-zero / no frame).

const RESULT = "\u0001MOZIA_RESULT\u0001";
const RPC = "\u0002MZFN_RPC\u0002";
const enc = new TextEncoder();

// Route all console output to stderr so stdout carries only protocol frames.
for (const level of ["log", "info", "warn", "error", "debug", "trace"]) {
  console[level] = (...args) => {
    try {
      Deno.stderr.writeSync(
        enc.encode(args.map((a) => (typeof a === "string" ? a : safeStringify(a))).join(" ") + "\n"),
      );
    } catch (_) {
      /* never let logging break the function */
    }
  };
}

function safeStringify(v) {
  try {
    return JSON.stringify(v, replacer);
  } catch (_) {
    return String(v);
  }
}

function replacer(_key, value) {
  if (typeof value === "bigint") return value.toString();
  if (typeof value === "function") return undefined;
  return value;
}

function writeStdout(s) {
  Deno.stdout.writeSync(enc.encode(s));
}

function frame(obj) {
  writeStdout(RESULT + safeStringify(obj) + "\n");
}

// --- line-delimited stdin: first line = envelope, later lines = broker replies ---
const pending = new Map();
let rpcSeq = 1;
let resolveEnvelope;
const envelopeReady = new Promise((r) => {
  resolveEnvelope = r;
});
let haveEnvelope = false;

function onLine(line) {
  if (line === "") return;
  if (!haveEnvelope) {
    haveEnvelope = true;
    try {
      resolveEnvelope(JSON.parse(line));
    } catch (_) {
      resolveEnvelope(null);
    }
    return;
  }
  if (line.startsWith(RPC)) {
    let msg;
    try {
      msg = JSON.parse(line.slice(RPC.length));
    } catch (_) {
      return;
    }
    const waiter = pending.get(msg.id);
    if (waiter) {
      pending.delete(msg.id);
      waiter(msg);
    }
  }
}

(async () => {
  const reader = Deno.stdin.readable.getReader();
  const dec = new TextDecoder();
  let buf = "";
  try {
    while (true) {
      const { value, done } = await reader.read();
      if (done) break;
      buf += dec.decode(value, { stream: true });
      let nl;
      while ((nl = buf.indexOf("\n")) >= 0) {
        onLine(buf.slice(0, nl));
        buf = buf.slice(nl + 1);
      }
    }
    if (buf) onLine(buf);
  } catch (_) {
    /* stdin closed */
  }
  // Fail any still-pending calls once the host closes stdin.
  for (const [, waiter] of pending) {
    waiter({ ok: false, error: { code: "BROKER_CLOSED", message: "host closed the broker" } });
  }
  pending.clear();
})();

function rpc(op, args) {
  const id = rpcSeq++;
  return new Promise((resolve, reject) => {
    pending.set(id, (msg) => {
      if (msg && msg.ok) resolve(msg.data);
      else reject(new Error((msg && msg.error && msg.error.message) || "broker call failed"));
    });
    writeStdout(RPC + JSON.stringify({ id, op, args }) + "\n");
  });
}

// context.mozia — scoped record access to the owning app, via the host broker (no network).
function makeMozia() {
  const records = {
    list: (collection, opts = {}) => rpc("records.list", { collection, ...opts }),
    get: (collection, id) => rpc("records.get", { collection, id }),
    create: (collection, data) => rpc("records.create", { collection, data }),
    update: (collection, id, data) => rpc("records.update", { collection, id, data }),
    delete: (collection, id) => rpc("records.delete", { collection, id }),
  };
  return { records };
}

async function main() {
  const envelope = await envelopeReady;
  if (!envelope) {
    frame({ ok: false, error: { code: "BAD_ENVELOPE", message: "invalid input envelope" } });
    return;
  }

  const entry = Deno.args[0];
  if (!entry) {
    frame({ ok: false, error: { code: "NO_ENTRYPOINT", message: "no entrypoint provided" } });
    return;
  }

  const context = {
    env: envelope.env || {},
    secrets: envelope.secrets || {},
    correlationId: envelope.context?.correlationId || null,
    depth: envelope.context?.depth ?? 0,
    mozia: envelope.context?.mozia ? makeMozia() : null,
  };

  let mod;
  try {
    mod = await import("./" + entry);
  } catch (e) {
    frame({ ok: false, error: { code: "MODULE_LOAD_ERROR", message: String((e && e.message) || e) } });
    return;
  }

  const handler = typeof mod.default === "function"
    ? mod.default
    : typeof mod.handler === "function"
    ? mod.handler
    : null;

  if (!handler) {
    frame({ ok: false, error: { code: "NO_HANDLER", message: "export a default function or `handler`" } });
    return;
  }

  try {
    const result = await handler(envelope.input, context);
    frame({ ok: true, result: result === undefined ? null : result });
  } catch (e) {
    frame({
      ok: false,
      error: {
        code: "FUNCTION_ERROR",
        message: String((e && e.message) || e),
        stack: typeof (e && e.stack) === "string" ? e.stack.slice(0, 4000) : undefined,
      },
    });
  }
}

main().catch((e) => {
  try {
    frame({ ok: false, error: { code: "BOOTSTRAP_ERROR", message: String((e && e.message) || e) } });
  } catch (_) {
    /* ignore */
  }
});
