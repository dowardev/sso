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
 */
import { spawn, spawnSync, type ChildProcessWithoutNullStreams } from 'node:child_process';
import { existsSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';

const repoRoot = resolve(__dirname, '..', '..', '..');
const script = resolve(repoRoot, 'scripts', 'dev-stop.sh');

const LISTENER_SOURCE = `
  const server = require('node:net').createServer((socket) => socket.end());
  server.listen(0, '127.0.0.1', () => console.log(String(server.address().port)));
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

afterEach(() => {
  for (const child of children.splice(0)) {
    child.kill('SIGKILL');
  }
});

/** Starts a process that listens on a free port and resolves with its port. */
async function startListener(params: { argv0: string; cwd: string }): Promise<{ port: number; child: ChildProcessWithoutNullStreams }> {
  const child = spawn(process.execPath, ['-e', LISTENER_SOURCE], {
    argv0: params.argv0,
    cwd: params.cwd,
    stdio: ['ignore', 'pipe', 'pipe'],
  }) as ChildProcessWithoutNullStreams;

  children.push(child);

  const port = await new Promise<number>((resolvePort, rejectPort) => {
    const timer = setTimeout(() => rejectPort(new Error('the listener did not report its port')), 5000);
    child.stdout.once('data', (chunk: Buffer) => {
      clearTimeout(timer);
      resolvePort(Number(chunk.toString().trim()));
    });
    child.once('exit', () => {
      clearTimeout(timer);
      rejectPort(new Error('the listener exited before reporting its port'));
    });
  });

  return { port, child };
}

/** Runs the stop script against one port and resolves with its result. */
function runStop(params: { port: number }): Promise<{ code: number; output: string }> {
  return new Promise((resolveRun) => {
    const child = spawn('sh', [script], {
      cwd: repoRoot,
      env: { ...process.env, FRONT_PORT: String(params.port), BACK_PORT: '1' },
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

function isAlive(child: ChildProcessWithoutNullStreams): boolean {
  return child.exitCode === null && child.signalCode === null;
}

async function waitForExit(child: ChildProcessWithoutNullStreams): Promise<boolean> {
  for (let attempt = 0; attempt < 30; attempt += 1) {
    if (!isAlive(child)) return true;
    await new Promise((resolveWait) => setTimeout(resolveWait, 100));
  }

  return !isAlive(child);
}

describe.skipIf(discoveryTools.length === 0)('the development stop script', () => {
  it('leaves a listener of another project alone and reports it', async () => {
    const { port, child } = await startListener({ argv0: 'node', cwd: '/tmp' });

    const result = await runStop({ port });

    expect(isAlive(child)).toBe(true);
    expect(result.code).toBe(1);
    expect(result.output).toMatch(new RegExp(`left pid [0-9]+ on port ${port} alone`));
  }, 20000);

  it('leaves a process that runs from the repository but is not a development server alone', async () => {
    const { port, child } = await startListener({ argv0: 'node', cwd: repoRoot });

    const result = await runStop({ port });

    expect(isAlive(child)).toBe(true);
    expect(result.code).toBe(1);
    expect(result.output).toMatch(new RegExp(`left pid [0-9]+ on port ${port} alone`));
  }, 20000);

  it('stops a development server of this project', async () => {
    const { port, child } = await startListener({ argv0: 'php artisan serve', cwd: repoRoot });

    const result = await runStop({ port });

    expect(await waitForExit(child)).toBe(true);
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

    expect(isAlive(client)).toBe(true);
    expect(result.code).toBe(1);
  }, 20000);
});

describe('the stop script itself', () => {
  it('exists and is a readable shell script', () => {
    expect(existsSync(script)).toBe(true);
  });
});
