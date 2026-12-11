import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const frontRoot = resolve(__dirname, '..', '..')

function readFrontFile(params: { path: string }): string {
  const { path } = params
  return readFileSync(resolve(frontRoot, path), 'utf8')
}

function objectBlockRange(params: { source: string; key: string }): { start: number; end: number } {
  const { source, key } = params
  const keyIndex = source.indexOf(`${key}: {`)

  expect(keyIndex, `the ${key} block is missing`).toBeGreaterThan(-1)

  const open = source.indexOf('{', keyIndex)
  let depth = 0

  for (let index = open; index < source.length; index++) {
    if (source[index] === '{') {
      depth++
    } else if (source[index] === '}') {
      depth--

      if (depth === 0) {
        return { start: open, end: index }
      }
    }
  }

  throw new Error(`the ${key} block is not balanced`)
}

describe('the frontend test tooling contract', () => {
  it('exposes a non-interactive unit test script that is the one CI runs', () => {
    const pkg = JSON.parse(readFrontFile({ path: 'package.json' }))

    expect(pkg.scripts['test:unit']).toBe('vitest run --coverage')
    expect(pkg.scripts['test:unit']).not.toContain('watch')
  })

  it('runs the same unit test command in CI that the package script exposes', () => {
    const ci = readFrontFile({ path: '../.github/workflows/ci.yml' })

    expect(ci).toContain('run: pnpm run test:unit')
    expect(ci).not.toContain('run: pnpm exec vitest run')
  })

  it('configures coverage inside the Vitest test block, not at the Vite root', () => {
    const source = readFrontFile({ path: 'vite.config.ts' })
    const testBlock = objectBlockRange({ source, key: 'test' })
    const coverageBlock = objectBlockRange({ source: source.slice(testBlock.start), key: 'coverage' })

    expect(coverageBlock.start).toBeGreaterThan(-1)
    expect(source.slice(0, testBlock.start)).not.toContain('coverage:')
    expect(source.slice(testBlock.start, testBlock.end)).toContain('coverage:')
    expect(source.slice(testBlock.start, testBlock.end)).toContain("provider: 'v8'")
    expect(source.slice(testBlock.start, testBlock.end)).toContain("'lcov'")
    expect(source.slice(testBlock.start, testBlock.end)).toContain("reportsDirectory: './coverage'")
  })
})
