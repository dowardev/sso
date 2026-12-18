import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import ts from 'typescript';

const frontRoot = resolve(__dirname, '..', '..');

function readFrontFile(params: { path: string }): string {
  const { path } = params;
  return readFileSync(resolve(frontRoot, path), 'utf8');
}

/**
 * The configuration is read with the TypeScript parser instead of with a
 * hand-written scanner: a scanner has to guess what every character means,
 * and a single regex literal or template expression is enough to make it
 * report a block boundary that does not exist.
 */
function parseSource(params: { source: string; fileName: string }): ts.SourceFile {
  const { source, fileName } = params;
  return ts.createSourceFile(fileName, source, ts.ScriptTarget.Latest, true, ts.ScriptKind.TS);
}

/**
 * The object that carries the settings of the configuration. It is either the
 * argument of `defineConfig` or the object that the function it receives
 * returns, which is the shape a configuration takes when it has to read the
 * environment.
 */
function viteConfigObject(params: { file: ts.SourceFile }): ts.ObjectLiteralExpression {
  const { file } = params;
  let config: ts.ObjectLiteralExpression | undefined;

  const visit = (node: ts.Node): void => {
    if (config) {
      return;
    }

    if (
      ts.isCallExpression(node) &&
      ts.isIdentifier(node.expression) &&
      node.expression.text === 'defineConfig'
    ) {
      const [argument] = node.arguments;

      if (argument && ts.isObjectLiteralExpression(argument)) {
        config = argument;
        return;
      }

      if (argument && (ts.isArrowFunction(argument) || ts.isFunctionExpression(argument))) {
        const returned = returnedObject({ node: argument });

        if (returned) {
          config = returned;
          return;
        }
      }
    }

    ts.forEachChild(node, visit);
  };

  visit(file);

  if (!config) {
    throw new Error('the Vite configuration object was not found');
  }

  return config;
}

/** The object that a function returns. */
function returnedObject(params: {
  node: ts.ArrowFunction | ts.FunctionExpression;
}): ts.ObjectLiteralExpression | undefined {
  const { node } = params;
  let found: ts.ObjectLiteralExpression | undefined;

  const visit = (child: ts.Node): void => {
    if (found) {
      return;
    }

    if (ts.isReturnStatement(child) && child.expression && ts.isObjectLiteralExpression(child.expression)) {
      found = child.expression;
      return;
    }

    ts.forEachChild(child, visit);
  };

  ts.forEachChild(node, visit);

  return found;
}

function propertyOf(params: {
  object: ts.ObjectLiteralExpression;
  name: string;
}): ts.PropertyAssignment | undefined {
  const { object, name } = params;

  return object.properties.find((property): property is ts.PropertyAssignment => {
    if (!ts.isPropertyAssignment(property)) {
      return false;
    }

    const key = property.name;

    if (ts.isIdentifier(key)) {
      return key.text === name;
    }

    if (ts.isStringLiteral(key)) {
      return key.text === name;
    }

    return false;
  });
}

function requireObjectLiteral(params: { node: ts.Node; label: string }): ts.ObjectLiteralExpression {
  const { node, label } = params;

  if (!ts.isObjectLiteralExpression(node)) {
    throw new Error(`${label} is not an object literal`);
  }

  return node;
}

function stringValueOf(params: { node: ts.Expression }): string | undefined {
  const { node } = params;

  return ts.isStringLiteral(node) ? node.text : undefined;
}

function stringArrayValueOf(params: { node: ts.Expression }): string[] {
  const { node } = params;

  if (!ts.isArrayLiteralExpression(node)) {
    return [];
  }

  return node.elements.filter(ts.isStringLiteral).map((element) => element.text);
}

/**
 * Returns the lines of one CI job, so a contract assertion cannot be
 * satisfied by a stale or commented occurrence elsewhere in the workflow.
 */
function ciJobBlock(params: { source: string; job: string }): string {
  const { source, job } = params;
  const lines = source.split('\n');
  const start = lines.findIndex((line) => line === `  ${job}:`);

  expect(start, `the ${job} job is missing`).toBeGreaterThan(-1);

  let end = lines.length;

  for (let index = start + 1; index < lines.length; index++) {
    if (/^ {2}[A-Za-z0-9_-]+:\s*$/.test(lines[index])) {
      end = index;
      break;
    }
  }

  return lines.slice(start, end).join('\n');
}

describe('the frontend test tooling contract', () => {
  it('exposes a non-interactive unit test script that is the one CI runs', () => {
    const pkg = JSON.parse(readFrontFile({ path: 'package.json' }));

    expect(pkg.scripts['test:unit']).toBe('vitest run --coverage');
    expect(pkg.scripts['test:unit']).not.toContain('watch');
  });

  it('runs the unit tests in CI through the package script', () => {
    const job = ciJobBlock({
      source: readFrontFile({ path: '../.github/workflows/ci.yml' }),
      job: 'frontend_test_unit',
    });

    expect(job).toContain('run: pnpm run test:unit');
    expect(job).not.toContain('vitest run');
  });

  it('configures coverage inside the Vitest test block, not at the Vite root', () => {
    const source = readFrontFile({ path: 'vite.config.ts' });
    const config = viteConfigObject({
      file: parseSource({ source, fileName: 'vite.config.ts' }),
    });

    expect(
      propertyOf({ object: config, name: 'coverage' }),
      'the coverage block is at the Vite root, where Vitest ignores it'
    ).toBeUndefined();

    const testProperty = propertyOf({ object: config, name: 'test' });

    if (!testProperty) {
      throw new Error('the test block is missing');
    }

    const testBlock = requireObjectLiteral({ node: testProperty.initializer, label: 'the test block' });
    const coverageProperty = propertyOf({ object: testBlock, name: 'coverage' });

    if (!coverageProperty) {
      throw new Error('the coverage block is missing from the test block');
    }

    const coverageBlock = requireObjectLiteral({
      node: coverageProperty.initializer,
      label: 'the coverage block',
    });
    const provider = propertyOf({ object: coverageBlock, name: 'provider' });
    const reporter = propertyOf({ object: coverageBlock, name: 'reporter' });
    const reportsDirectory = propertyOf({ object: coverageBlock, name: 'reportsDirectory' });

    expect(provider && stringValueOf({ node: provider.initializer })).toBe('v8');
    expect(reporter ? stringArrayValueOf({ node: reporter.initializer }) : []).toContain('text');
    expect(reporter ? stringArrayValueOf({ node: reporter.initializer }) : []).toContain('lcov');
    expect(reportsDirectory && stringValueOf({ node: reportsDirectory.initializer })).toBe('./coverage');
  });

  it('keeps the coverage provider on the same vitest version', () => {
    const pkg = JSON.parse(readFrontFile({ path: 'package.json' }));

    expect(pkg.devDependencies['@vitest/coverage-v8']).toBe(pkg.devDependencies.vitest);
  });
});
