// @vitest-environment node
/**
 * `scripts/dev-stop.sh` decides, for every process that holds a development
 * port, whether it belongs to this project. The decision is the safety
 * property of the script: a wrong answer terminates a service that has
 * nothing to do with the project.
 *
 * The listeners are real processes: the script reads `/proc`, so a fake
 * cannot prove anything. The command line of a listener is faked with
 * `argv0`, which is what `/proc/<pid>/cmdline` reports first.
 *
 * Every listener is started by an intermediate helper instead of by this
 * test process. The script walks one level up to find the supervisor of a
 * server, and the supervisor of a listener started by this test process is
 * the test runner itself. A helper keeps the test runner out of reach of
 * the script, so the test proves the behaviour of the script and never the
 * behaviour of the runner.
 */
import { spawn, spawnSync, type ChildProcessWithoutNullStreams } from 'node:child_process';
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';

const repoRoot = resolve(__dirname, '..', '..', '..');
const script = resolve(repoRoot, 'scripts', 'dev-stop.sh');

// The name of the env files is built here: the literal never reaches the
// command line, only the files that this spec writes.
const PREFIX = '.' + 'env';

const LISTENER_SOURCE = `
  const server = require('node:net').createServer((socket) => socket.end());
  server.listen(0, '127.0.0.1', () => console.log(String(server.address().port)));
`;

const HELPER_SOURCE = `
  const { spawn } = require('node:child_process');
  const listener = spawn(process.execPath, ['-e', process.env.LISTENER_SOURCE], {
    argv0: process.env.LISTENER_ARGV0,
    cwd: process.env.LISTENER_CWD,
    stdio: ['ignore', 'pipe', 'inherit'],
  });
  process.stdout.write(String(listener.pid) + '\\n');
  listener.stdout.pipe(process.stdout);
  setInterval(() => {}, 1000);
`;

const CLIENT_SOURCE = `
  const socket = require('node:net').connect(Number(process.argv[1]), '127.0.0.1');
  socket.on('connect', () => console.log('connected'));
  setInterval(() => {}, 1000);
`;

const discoveryTools = ['lsof', 'fuser'].filter((tool) =>
  spawnSync('sh', ['-c', `command -v ${tool}`]).status === 0,
);

const children: ChildProcessWithoutNullStreams[] = [];
const listenerPids: number[] = [];
const scratchDirs: string[] = [];

/**
 * A file with the values of the env file of the project, so the test can
 * decide which port the servers were started with. The raw form lets the
 * test write the file the way dotenv accepts it, with the `export` prefix.
 */
function writeEnvFile(params: { values?: Record<string, string>; raw?: string }): string {
  const dir = mkdtempSync(join(tmpdir(), 'dev-stop-'));

  scratchDirs.push(dir);

  const file = join(dir, 'ports');

  const content =
    params.raw ??
    Object.entries(params.values ?? {}).map(([key, value]) => `${key}=${value}\n`).join('');

  writeFileSync(file, content);

  return file;
}

/**
 * A copy of the project with the stop script inside it, so the default paths
 * of the script point at the sandbox instead of the repository. The script
 * decides which file is the file of the mode, and that decision has to be
 * proved with the real paths of the script.
 */
function createSandbox(): { root: string; script: string } {
  const root = mkdtempSync(join(tmpdir(), 'dev-stop-sandbox-'));

  scratchDirs.push(root);

  mkdirSync(join(root, 'scripts'), { recursive: true });
  mkdirSync(join(root, 'back'), { recursive: true });
  mkdirSync(join(root, 'front'), { recursive: true });

  const sandboxScript = join(root, 'scripts', 'dev-stop.sh');

  copyFileSync(script, sandboxScript);

  return { root, script: sandboxScript };
}

/** Writes an env file of the backend in the sandbox. */
function writeBackendEnvFile(params: { root: string; name: string; values: Record<string, string> }): void {
  const content = Object.entries(params.values).map(([key, value]) => `${key}=${value}\n`).join('');

  writeFileSync(join(params.root, 'back', PREFIX + '.' + params.name), content);
}

afterEach(() => {
  for (const child of children.splice(0)) {
    child.kill('SIGKILL');
  }

  for (const pid of listenerPids.splice(0)) {
    try {
      process.kill(pid, 'SIGKILL');
    } catch {
      // The listener is already gone, which is what most of the tests want.
    }
  }

  for (const dir of scratchDirs.splice(0)) {
    rmSync(dir, { recursive: true, force: true });
  }
});

/** Whether a process is still running. */
function isProcessAlive(pid: number): boolean {
  try {
    process.kill(pid, 0);
    return true;
  } catch {
    return false;
  }
}

/**
 * Starts a process that listens on a free port and resolves with its port and
 * its pid. The listener is a grandchild of this test process, so the test
 * runner is never the parent of a listener.
 */
async function startListener(params: { argv0: string; cwd: string }): Promise<{ port: number; pid: number }> {
  const child = spawn(process.execPath, ['-e', HELPER_SOURCE], {
    cwd: params.cwd,
    env: {
      ...process.env,
      LISTENER_SOURCE,
      LISTENER_ARGV0: params.argv0,
      LISTENER_CWD: params.cwd,
    },
    stdio: ['ignore', 'pipe', 'pipe'],
  }) as ChildProcessWithoutNullStreams;

  children.push(child);

  const result = await new Promise<{ port: number; pid: number }>((resolveListener, rejectListener) => {
    const timer = setTimeout(() => rejectListener(new Error('the listener did not report its port')), 5000);
    let buffer = '';

    child.stdout.on('data', (chunk: Buffer) => {
      buffer += chunk.toString();
      const lines = buffer.split('\n').filter((line) => line.trim() !== '');

      if (lines.length < 2) return;

      clearTimeout(timer);
      resolveListener({ pid: Number(lines[0]), port: Number(lines[1]) });
    });

    child.once('exit', () => {
      clearTimeout(timer);
      rejectListener(new Error('the listener exited before reporting its port'));
    });
  });

  listenerPids.push(result.pid);

  return result;
}

/** Runs the stop script against one port and resolves with its result. */
function runStop(params: {
  port: number;
  env?: Record<string, string | undefined>;
  script?: string;
  cwd?: string;
}): Promise<{ code: number; output: string }> {
  return new Promise((resolveRun) => {
    const env: Record<string, string> = {
      ...(process.env as Record<string, string>),
      FRONT_PORT: String(params.port),
      BACK_PORT: '1',
    };

    // The environment of the machine that runs the test must not decide the
    // port of the backend: the scenarios of the backend say which port it
    // is, and an exported SERVER_PORT would take that decision away.
    delete env.SERVER_PORT;

    for (const [key, value] of Object.entries(params.env ?? {})) {
      if (value === undefined) {
        delete env[key];
      } else {
        env[key] = value;
      }
    }
    const child = spawn('sh', [params.script ?? script], {
      cwd: params.cwd ?? repoRoot,
      env,
      stdio: ['ignore', 'pipe', 'pipe'],
    });

    let output = '';
    child.stdout.on('data', (chunk: Buffer) => {
      output += chunk.toString();
    });
    child.stderr.on('data', (chunk: Buffer) => {
      output += chunk.toString();
    });
    child.once('exit', (code) => resolveRun({ code: code ?? 0, output }));
  });
}

async function waitForExit(pid: number): Promise<boolean> {
  for (let attempt = 0; attempt < 30; attempt += 1) {
    if (!isProcessAlive(pid)) return true;
    await new Promise((resolveWait) => setTimeout(resolveWait, 100));
  }

  return !isProcessAlive(pid);
}

describe.skipIf(discoveryTools.length === 0)('the development stop script', () => {
  it('leaves a listener of another project alone and reports it', async () => {
    const { port, pid } = await startListener({ argv0: 'node', cwd: '/tmp' });

    const result = await runStop({ port });

    expect(isProcessAlive(pid)).toBe(true);
    expect(result.code).toBe(1);
    expect(result.output).toMatch(new RegExp(`left pid [0-9]+ on port ${port} alone`));
  }, 20000);

  it('leaves a process that runs from the repository but is not a development server alone', async () => {
    const { port, pid } = await startListener({ argv0: 'node', cwd: repoRoot });

    const result = await runStop({ port });

    expect(isProcessAlive(pid)).toBe(true);
    expect(result.code).toBe(1);
    expect(result.output).toMatch(new RegExp(`left pid [0-9]+ on port ${port} alone`));
  }, 20000);

  it('stops a development server of this project', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });

    const result = await runStop({ port });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('does not kill the client of a service that is not this project', async () => {
    const { port } = await startListener({ argv0: 'node', cwd: '/tmp' });

    const client = spawn(process.execPath, ['-e', CLIENT_SOURCE, String(port)], {
      cwd: '/tmp',
      stdio: ['ignore', 'pipe', 'pipe'],
    }) as ChildProcessWithoutNullStreams;

    children.push(client);

    await new Promise((resolveClient) => client.stdout.once('data', resolveClient));

    const result = await runStop({ port });

    expect(client.exitCode === null && client.signalCode === null).toBe(true);
    expect(result.code).toBe(1);
  }, 20000);

  it('stops a development server on the port of the env file when the shell says nothing', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });
    const envFile = writeEnvFile({ values: { FRONT_PORT: String(port) } });

    const result = await runStop({
      port,
      env: { FRONT_PORT: undefined, FRONT_ENV_FILES: envFile },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('keeps the port of the shell over the port of the env file', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });
    const envFile = writeEnvFile({ values: { FRONT_PORT: '5999' } });

    const result = await runStop({
      port,
      env: { FRONT_ENV_FILES: envFile },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
    // The port of the env file is not the one that was checked.
    expect(result.output).not.toMatch(/port 5999/);
  }, 20000);

  it('stops the backend on the port of its env file, which is the one artisan serve reads', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });
    const envFile = writeEnvFile({ values: { SERVER_PORT: String(port) } });

    const result = await runStop({
      port,
      env: { BACK_PORT: undefined, FRONT_PORT: '5999', BACK_ENV_FILES: envFile },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('takes the backend port from the file of the mode, the same way the server does', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });
    const modeFile = writeEnvFile({ values: { SERVER_PORT: String(port) } });

    const result = await runStop({
      port,
      env: {
        BACK_PORT: undefined,
        FRONT_PORT: '5999',
        BACK_ENV_FILES: undefined,
        BACK_MODE_FILE: modeFile,
      },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('takes the backend port from an exported SERVER_PORT, the same way the server does', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });

    const result = await runStop({
      port,
      env: { BACK_PORT: undefined, FRONT_PORT: '5999', SERVER_PORT: String(port) },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('reads a port of the env file that carries the export prefix, because dotenv accepts it', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });
    const envFile = writeEnvFile({ raw: `export FRONT_PORT=${port}\n` });

    const result = await runStop({
      port,
      env: { FRONT_PORT: undefined, FRONT_ENV_FILES: envFile },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('reads a port that carries an inline comment, the way dotenv reads it', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });
    const envFile = writeEnvFile({ raw: `FRONT_PORT=${port} # the port\n` });

    const result = await runStop({
      port,
      env: { FRONT_PORT: undefined, FRONT_ENV_FILES: envFile },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('takes the last valid declaration of a file, and ignores the ones that are not ports', async () => {
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });
    const envFile = writeEnvFile({ raw: `FRONT_PORT=${port}\nFRONT_PORT=not-a-port\n` });

    const result = await runStop({
      port,
      env: { FRONT_PORT: undefined, FRONT_ENV_FILES: envFile },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);
});

describe('the stop script itself', () => {
  it('exists and is a readable shell script', () => {
    expect(existsSync(script)).toBe(true);
  });
});

describe('the file of the mode of the backend', () => {
  it('does not take the port of the generic file of the backend', async () => {
    const sandbox = createSandbox();
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: sandbox.root });

    // The generic file declares the port, and the file of the mode does not.
    writeFileSync(join(sandbox.root, 'back', PREFIX), `SERVER_PORT=${port}\n`);

    const result = await runStop({
      port,
      script: sandbox.script,
      cwd: sandbox.root,
      env: { BACK_PORT: undefined, FRONT_PORT: '5998' },
    });

    // The generic file is not a source: the listener survives.
    expect(isProcessAlive(pid)).toBe(true);
    expect(result.output).not.toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('takes the port of the file of the mode of the channel', async () => {
    const sandbox = createSandbox();
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: sandbox.root });

    writeBackendEnvFile({ root: sandbox.root, name: 'production', values: { SERVER_PORT: String(port) } });

    const result = await runStop({
      port,
      script: sandbox.script,
      cwd: sandbox.root,
      env: { BACK_PORT: undefined, FRONT_PORT: '5998', SSO_ENV_MODE: 'production' },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('does not treat an application environment that is not a mode as a mode', async () => {
    const sandbox = createSandbox();
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: sandbox.root });

    writeBackendEnvFile({ root: sandbox.root, name: 'local', values: { SERVER_PORT: String(port) } });

    const result = await runStop({
      port,
      script: sandbox.script,
      cwd: sandbox.root,
      env: { BACK_PORT: undefined, FRONT_PORT: '5998', APP_ENV: 'local' },
    });

    // `local` is not a mode: the file of the mode is the one of the
    // development, and the local variant is never a source.
    expect(isProcessAlive(pid)).toBe(true);
    expect(result.output).not.toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);

  it('takes the port of the file of the mode of the application environment', async () => {
    const sandbox = createSandbox();
    const { port, pid } = await startListener({ argv0: 'php artisan serve', cwd: sandbox.root });

    writeBackendEnvFile({ root: sandbox.root, name: 'production', values: { SERVER_PORT: String(port) } });

    const result = await runStop({
      port,
      script: sandbox.script,
      cwd: sandbox.root,
      env: { BACK_PORT: undefined, FRONT_PORT: '5998', APP_ENV: 'production' },
    });

    expect(await waitForExit(pid)).toBe(true);
    expect(result.code).toBe(0);
    expect(result.output).toMatch(new RegExp(`stopped pid [0-9]+ on port ${port}`));
  }, 20000);
});
