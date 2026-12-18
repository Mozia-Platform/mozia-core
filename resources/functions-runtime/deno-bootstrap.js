// Mozia OSS Functions Runtime — Deno sandbox bootstrap (Core 1.6.0).
//
// Runs INSIDE the isolated sandbox. The host (DenoSubprocessProvider / GvisorContainerProvider) runs:
//   deno run --deny-net --deny-read --deny-write --deny-env --deny-run --deny-ffi --deny-sys \
//            [--allow-net=host] _mozia_bootstrap.js ./<entrypoint>
// and feeds a single JSON envelope on STDIN:
//   { input, env, secrets, context: { correlationId, depth, mozia: { token, apiBase } | null } }
//
// Contract:
//  - The envelope arrives on stdin so secrets NEVER appear on argv or in the process environment.
//  - The user module's default export (or a named `handler`) is called: handler(input, context).
//  - context = { env, secrets, correlationId, depth, mozia }. Secrets are plain values here, inside
//    the sandbox only; the host redacts them from captured logs.
//  - The return value (awaited) is framed on STDOUT as one line:  <SENTINEL> + JSON.
//  - Everything the function prints (console.*) is redirected to STDERR = logs. The host treats the
//    sentinel-framed stdout line as the result and all other stdout/stderr as bounded logs.
//  - Uncaught errors / rejections are framed as an error result; the process still exits 0 so the host
//    distinguishes a function-level failure (reported) from an isolation fault (non-zero/no frame).

const SENTINEL = "\u0001MOZIA_RESULT\u0001";

// Route all console output to stderr so stdout carries only the framed result.
for (const level of ["log", "info", "warn", "error", "debug", "trace"]) {
  console[level] = (...args) => {
    try {
      const line = args
        .map((a) => (typeof a === "string" ? a : safeStringify(a)))
        .join(" ");
      Deno.stderr.writeSync(new TextEncoder().encode(line + "\n"));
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

// Bound accidental huge/circular structures in the result; the host also hard-caps output bytes.
function replacer(_key, value) {
  if (typeof value === "bigint") return value.toString();
  if (typeof value === "function") return undefined;
  return value;
}

async function readStdin() {
  const chunks = [];
  const buf = new Uint8Array(65536);
  while (true) {
    const n = await Deno.stdin.read(buf);
    if (n === null) break;
    chunks.push(buf.slice(0, n));
  }
  let total = 0;
  for (const c of chunks) total += c.length;
  const out = new Uint8Array(total);
  let off = 0;
  for (const c of chunks) {
    out.set(c, off);
    off += c.length;
  }
  return new TextDecoder().decode(out);
}

function frame(obj) {
  Deno.stdout.writeSync(new TextEncoder().encode(SENTINEL + safeStringify(obj) + "\n"));
}

async function main() {
  let envelope;
  try {
    envelope = JSON.parse(await readStdin());
  } catch (_) {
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
    mozia: envelope.context?.mozia || null,
  };

  let mod;
  try {
    mod = await import("./" + entry);
  } catch (e) {
    frame({ ok: false, error: { code: "MODULE_LOAD_ERROR", message: String(e && e.message || e) } });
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
