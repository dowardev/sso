import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const frontRoot = resolve(__dirname, '..', '..')

function readFrontFile(params: { path: string }): string {
  const { path } = params
  return readFileSync(resolve(frontRoot, path), 'utf8')
}

/**
 * Blanks the comments and the content of the string literals of a source
 * file, keeping its length, so the brace counter below only sees the
 * structure of the file. A brace inside a comment or inside a string is not
 * a block boundary: a URL such as 'http://localhost:8001/api' would
 * otherwise truncate the scan.
 */
function blankCommentsAndStrings(params: { source: string }): string {
  const { source } = params
  const chars = source.split('')
  let state: 'code' | 'line' | 'block' | 'single' | 'double' | 'template' = 'code'
  let index = 0

  while (index < chars.length) {
    const char = chars[index]
    const next = chars[index + 1]

    if (state === 'code') {
      if (char === '/' && next === '/') {
        state = 'line'
        chars[index] = ' '
        chars[index + 1] = ' '
        index += 2

        continue
      }

      if (char === '/' && next === '*') {
        state = 'block'
        chars[index] = ' '
        chars[index + 1] = ' '
        index += 2

        continue
      }

      if (char === "'") {
        state = 'single'
        index++

        continue
      }

      if (char === '"') {
        state = 'double'
        index++

        continue
      }

      if (char === '`') {
        state = 'template'
        index++

        continue
      }

      index++

      continue
    }

    if (state === 'line') {
      if (char === '\n') {
        state = 'code'
        index++

        continue
      }

      chars[index] = ' '
      index++

      continue
    }

    if (state === 'block') {
      if (char === '*' && next === '/') {
        chars[index] = ' '
        chars[index + 1] = ' '
        index += 2
        state = 'code'

        continue
      }

      if (char !== '\n') {
        chars[index] = ' '
      }

      index++

      continue
    }

    if (char === '\\') {
      chars[index] = ' '

      if (next !== undefined) {
        chars[index + 1] = ' '
      }

      index += 2

      continue
    }

    if ((state === 'single' && char === "'") || (state === 'double' && char === '"') || (state === 'template' && char === '`')) {
      state = 'code'
      index++

      continue
    }

    if (char !== '\n') {
      chars[index] = ' '
    }

    index++
  }

  return chars.join('')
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

/**
 * Returns the lines of one CI job, so a contract assertion cannot be
 * satisfied by a stale or commented occurrence elsewhere in the workflow.
 */
function ciJobBlock(params: { source: string; job: string }): string {
  const { source, job } = params
  const lines = source.split('\n')
  const start = lines.findIndex((line) => line === `  ${job}:`)

  expect(start, `the ${job} job is missing`).toBeGreaterThan(-1)

  let end = lines.length

  for (let index = start + 1; index < lines.length; index++) {
    if (/^ {2}[A-Za-z0-9_-]+:\s*$/.test(lines[index])) {
      end = index
      break
    }
  }

  return lines.slice(start, end).join('\n')
}

describe('the frontend test tooling contract', () => {
  it('exposes a non-interactive unit test script that is the one CI runs', () => {
    const pkg = JSON.parse(readFrontFile({ path: 'package.json' }))

    expect(pkg.scripts['test:unit']).toBe('vitest run --coverage')
    expect(pkg.scripts['test:unit']).not.toContain('watch')
  })

  it('runs the unit tests in CI through the package script', () => {
    const job = ciJobBlock({ source: readFrontFile({ path: '../.github/workflows/ci.yml' }), job: 'frontend_test_unit' })

    expect(job).toContain('run: pnpm run test:unit')
    expect(job).not.toContain('vitest run')
  })

  it('configures coverage inside the Vitest test block, not at the Vite root', () => {
    const source = readFrontFile({ path: 'vite.config.ts' })
    const structure = blankCommentsAndStrings({ source })
    const testBlock = objectBlockRange({ source: structure, key: 'test' })
    const coverageBlock = objectBlockRange({ source: structure.slice(testBlock.start), key: 'coverage' })
    const coverageStart = testBlock.start + coverageBlock.start

    expect(coverageStart).toBeGreaterThan(testBlock.start)
    expect(coverageStart).toBeLessThan(testBlock.end)
    expect(structure.slice(0, testBlock.start)).not.toContain('coverage:')
    expect(source.slice(testBlock.start, testBlock.end)).toContain("provider: 'v8'")
    expect(source.slice(testBlock.start, testBlock.end)).toContain("'lcov'")
    expect(source.slice(testBlock.start, testBlock.end)).toContain("reportsDirectory: './coverage'")
  })

  it('keeps the coverage provider on the same vitest version', () => {
    const pkg = JSON.parse(readFrontFile({ path: 'package.json' }))

    expect(pkg.devDependencies['@vitest/coverage-v8']).toBe(pkg.devDependencies.vitest)
  })
})
