import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'

// A component that reaches into `vendor/` by a relative path resolves from this repository's layout
// only: in an installed copy the add-on itself sits in `vendor/`, so a site had to patch the source
// (UAMS-Web/aether-schema#45). Shared components are imported through an alias in `vite.config.js`.
const ROOT = join(import.meta.dirname, '..')
const ALIAS = '@aether-fieldtypes'

// The specifier of every static import, re-export, and dynamic import
const specifiers = (source) =>
    [...source.matchAll(/(?:\bfrom\s*|\bimport\s*\(?\s*)['"`]([^'"`]+)['"`]/g)].map((match) => match[1])

const reachesIntoVendor = (specifier) => specifier.startsWith('.') && specifier.split('/').includes('vendor')

const sources = readdirSync(join(ROOT, 'resources', 'js'), { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile() && /\.(vue|js|ts)$/.test(entry.name))
    .map((entry) => join(entry.parentPath, entry.name))

const imports = sources.flatMap((file) =>
    specifiers(readFileSync(file, 'utf8')).map((specifier) => ({ file: relative(ROOT, file), specifier })),
)

describe('the Control Panel sources', () => {
    it.each([
        "import Shell from '../../../../vendor/uams-web/aether-fieldtypes/Shell.vue';",
        "export { Shell } from '../vendor/Shell.vue'",
        "const Shell = () => import('./vendor/Shell.vue')",
        "import '../../vendor/styles.js'",
    ])('are read well enough to catch %s', (line) => {
        expect(specifiers(line).filter(reachesIntoVendor)).toHaveLength(1)
    })

    it('import nothing through a relative vendor/ path', () => {
        expect(sources.length).toBeGreaterThan(0)
        expect(imports.filter(({ specifier }) => reachesIntoVendor(specifier))).toEqual([])
    })

    it('import through the shared fieldtype alias only files that exist', () => {
        const shared = imports.filter(({ specifier }) => specifier.startsWith(`${ALIAS}/`))
        const base = join(ROOT, 'vendor', 'uams-web', 'aether-fieldtypes', 'resources', 'js')

        expect(shared.length).toBeGreaterThan(0)

        // Composer's vendor tree is absent only where no install ran, and CI runs one first
        expect(shared.filter(({ specifier }) => !existsSync(join(base, specifier.slice(ALIAS.length + 1))))).toEqual([])
    })
})
