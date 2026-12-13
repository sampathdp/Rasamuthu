// Starts the Laravel API (../backend) and the Next.js dev server together.
//
// The API address comes from API_BASE_URL (environment, then .env.local, then .env).
// The API is started only when that address is on this machine and nothing answers
// there yet. If it is already running (for example in another terminal), it is reused.
// Stopping this script (Ctrl+C) stops both servers.

import { spawn, spawnSync } from "node:child_process";
import { existsSync, readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const backendDir = resolve(root, "../backend");
const isWindows = process.platform === "win32";
const DEFAULT_API = "http://127.0.0.1:8010";

/** Reads KEY=value lines; ignores comments and blank lines. */
function readEnvFile(file) {
  const out = {};
  if (!existsSync(file)) return out;
  for (const line of readFileSync(file, "utf8").split(/\r?\n/)) {
    const m = /^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/.exec(line);
    if (m) out[m[1]] = m[2].replace(/^(['"])(.*)\1$/, "$2");
  }
  return out;
}

const fileEnv = { ...readEnvFile(join(root, ".env")), ...readEnvFile(join(root, ".env.local")) };
const apiBase = process.env.API_BASE_URL || fileEnv.API_BASE_URL || DEFAULT_API;
// PHP used for the API (needs 8.4+). Set PHP_BINARY when the `php` on PATH is older, e.g. XAMPP 8.2.
const phpBinary = process.env.PHP_BINARY || fileEnv.PHP_BINARY || "php";
const api = new URL(apiBase);
const apiPort = api.port || (api.protocol === "https:" ? "443" : "80");
const isLocal = ["127.0.0.1", "localhost", "[::1]"].includes(api.hostname);

const children = [];

function prefix(stream, label, color) {
  let buffer = "";
  stream.on("data", (chunk) => {
    buffer += chunk.toString();
    const lines = buffer.split(/\r?\n/);
    buffer = lines.pop() ?? "";
    for (const line of lines) if (line.trim()) process.stdout.write(`\x1b[${color}m[${label}]\x1b[0m ${line}\n`);
  });
}

function run(label, color, command, args, cwd, env = process.env) {
  // No shell: arguments are passed as-is. The API uses PHP_BINARY, else `php` on PATH (8.4+ needed).
  const child = spawn(command, args, { cwd, env, stdio: ["ignore", "pipe", "pipe"] });
  child.on("error", (err) => {
    process.stdout.write(`\x1b[${color}m[${label}]\x1b[0m could not start ${command}: ${err.message}\n`);
    shutdown(1);
  });
  prefix(child.stdout, label, color);
  prefix(child.stderr, label, color);
  child.on("exit", (code) => {
    process.stdout.write(`\x1b[${color}m[${label}]\x1b[0m stopped${code ? ` (exit code ${code})` : ""}\n`);
    shutdown(code ?? 0);
  });
  children.push(child);
  return child;
}

let stopping = false;
function shutdown(code) {
  if (stopping) return;
  stopping = true;
  for (const child of children) {
    if (child.exitCode !== null || !child.pid) continue;
    // `php artisan serve` starts its own `php -S` child, so the whole tree must go.
    if (isWindows) spawnSync("taskkill", ["/pid", String(child.pid), "/T", "/F"], { stdio: "ignore" });
    else child.kill("SIGTERM");
  }
  process.exit(code);
}
process.on("SIGINT", () => shutdown(0));
process.on("SIGTERM", () => shutdown(0));

/** "erp" when the Rasamuthu API answers, "other" when a different app does, "none" when nothing does. */
async function probeApi() {
  try {
    const res = await fetch(new URL("/api/v1/auth/me", api), { headers: { Accept: "application/json" }, signal: AbortSignal.timeout(1500) });
    const body = await res.json().catch(() => null);
    return res.status === 401 && body?.error?.code === "UNAUTHENTICATED" ? "erp" : "other";
  } catch {
    return "none";
  }
}

async function waitForApi() {
  for (let i = 0; i < 60; i++) {
    if ((await probeApi()) === "erp") return true;
    await new Promise((r) => setTimeout(r, 500));
  }
  return false;
}

let existing = "none";
if (!isLocal) {
  console.log(`API_BASE_URL is ${apiBase}; not on this machine, so the API is not started here.`);
} else if ((existing = await probeApi()) === "erp") {
  console.log(`The ERP API is already running at ${apiBase}; using it.`);
} else if (existing === "other") {
  console.error(`Another application is using ${apiBase}. Set API_BASE_URL in .env.local to a free port (for example http://127.0.0.1:8010) and run again.`);
  // Set the exit code and let Node finish: process.exit() right after fetch() can crash Node on Windows.
  process.exitCode = 1;
} else if (!existsSync(join(backendDir, "artisan"))) {
  console.log(`No Laravel backend found at ${backendDir}; start the API yourself at ${apiBase}.`);
} else {
  run("api", "35", phpBinary, ["artisan", "serve", `--host=${api.hostname.replace(/^\[|\]$/g, "")}`, `--port=${apiPort}`, "--no-reload"], backendDir);
  waitForApi().then((ok) =>
    console.log(ok ? `\x1b[35m[api]\x1b[0m ready at ${apiBase}` : `\x1b[35m[api]\x1b[0m did not answer at ${apiBase} after 30 s; check the output above.`),
  );
}

if (existing !== "other") {
  const nextBin = createRequire(join(root, "package.json")).resolve("next/dist/bin/next");
  run("web", "36", process.execPath, [nextBin, "dev", ...process.argv.slice(2)], root, { ...process.env, API_BASE_URL: apiBase });
}
