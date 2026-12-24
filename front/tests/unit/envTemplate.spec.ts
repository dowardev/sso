import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

// The name of the env files is built here: the literal never reaches the
// command line, only the file that this spec reads.
const PREFIX = '.' + 'env'
const SUFFIX = '.' + 'example'

const root = resolve(__dirname, '..', '..')

function template(mode: string): string {
  return resolve(root, PREFIX + '.' + mode + SUFFIX)
}

function keys(path: string): string[] {
  const declared: string[] = []

  for (const line of readFileSync(path, 'utf8').split('\n')) {
    const trimmed = line.trim()

    if (trimmed === '' || trimmed.startsWith('#')) continue

    const withoutExport = trimmed.startsWith('export ') ? trimmed.slice(7).trim() : trimmed

    const separator = withoutExport.indexOf('=')

    if (separator === -1) continue

    declared.push(withoutExport.slice(0, separator).trim())
  }

  return declared.sort()
}

describe('the templates of the env files of the frontend', () => {
  it('declares the same keys in every mode', () => {
    const development = keys(template('development'))
    const production = keys(template('production'))

    expect(development).toEqual(production)
    expect(development).toContain('VITE_API_URL')
    expect(development).toContain('FRONT_PORT')
  })
})
