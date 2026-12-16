/**
 * Fails when a docs page, a paragraph, a table cell or a list item is too long to find an answer in.
 *
 *   npm run check              check every page
 *   npm run check -- --lower   after shortening a page, lower its allowance to the new size
 *
 * Pages that were over a limit when this check came in have an allowance in `length-baseline.json`.
 * An allowance only goes down: a page can neither grow past it nor stay far below it.
 */
import { readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const PAGE_WORDS = 1200
const PARAGRAPH_WORDS = 100
const ENTRY_WORDS = 40

/** A page's allowance is a multiple of this, so a one-word edit does not make the baseline stale. */
const PAGE_STEP = 50

const here = dirname(fileURLToPath(import.meta.url))
const docs = join(here, '..')
const baselineFile = join(here, 'length-baseline.json')
const lower = process.argv.includes('--lower')

const countWords = text => text.split(/\s+/).filter(Boolean).length

/** Every paragraph, table cell and list item outside a code block that is over its limit. */
const longBlocks = markdown => {
    const found = []
    let block = null
    let fence = null

    const close = () => {
        if (block) {
            const words = countWords(block.text)
            const limit = block.kind === 'paragraph' ? PARAGRAPH_WORDS : ENTRY_WORDS

            if (words > limit) {
                found.push({ kind: block.kind, line: block.line, words, limit })
            }
        }

        block = null
    }

    const open = (kind, line, text) => {
        close()
        block = { kind, line, text }
    }

    markdown.split('\n').forEach((raw, index) => {
        const line = index + 1
        const text = raw.trim()
        const marker = text.match(/^(`{3,}|~{3,})/)?.[1]

        if (fence) {
            if (marker?.startsWith(fence) && text === marker) {
                fence = null
            }
        } else if (marker) {
            close()
            fence = marker
        } else if (text === '' || /^#{1,6} /.test(text)) {
            close()
        } else if (text.startsWith('|')) {
            for (const cell of text.split(/(?<!\\)\|/)) {
                open('table cell', line, cell)
            }

            close()
        } else if (/^([-*+]|\d+\.) /.test(text)) {
            open('list item', line, text.replace(/^\S+ /, ''))
        } else if (block) {
            block.text += ` ${text}`
        } else {
            open('paragraph', line, text)
        }
    })

    close()

    return found
}

const baseline = JSON.parse(readFileSync(baselineFile, 'utf-8'))
const pages = readdirSync(docs).filter(file => /^\d+-.+\.md$/.test(file)).sort()
const slug = file => file.replace(/^\d+-|\.md$/g, '')
const problems = []
const lowered = {}

for (const file of pages) {
    const markdown = readFileSync(join(docs, file), 'utf-8')
    const words = countWords(markdown)
    const blocks = longBlocks(markdown)
    const allowed = { words: PAGE_WORDS, blocks: 0, ...baseline[slug(file)] }
    const needed = {
        words: Math.max(PAGE_WORDS, Math.ceil(words / PAGE_STEP) * PAGE_STEP),
        blocks: blocks.length,
    }

    if (words > allowed.words) {
        problems.push(`${file}: ${words} words, ${allowed.words} allowed. Shorten the page or split it.`)
    }

    if (blocks.length > allowed.blocks) {
        problems.push(
            `${file}: blocks over their limit: ${blocks.length}, allowed: ${allowed.blocks}. Split or shorten at least ${blocks.length - allowed.blocks} of:`,
            ...blocks.map(({ kind, line, words: size, limit }) => `    ${file}:${line} ${kind} of ${size} words (limit ${limit})`),
        )
    }

    if (!lower && (needed.words < allowed.words || needed.blocks < allowed.blocks)) {
        problems.push(`${file} is shorter than its allowance. Run "npm run check -- --lower" in docs/ and commit the baseline.`)
    }

    const next = {
        words: Math.min(allowed.words, needed.words),
        blocks: Math.min(allowed.blocks, needed.blocks),
    }

    if (next.words > PAGE_WORDS || next.blocks > 0) {
        lowered[slug(file)] = next
    }
}

const gone = Object.keys(baseline).filter(page => !pages.some(file => slug(file) === page))

if (lower) {
    writeFileSync(baselineFile, `${JSON.stringify(lowered, null, 4)}\n`)
} else if (gone.length > 0) {
    problems.push(`length-baseline.json names pages that do not exist: ${gone.join(', ')}. Run "npm run check -- --lower" in docs/.`)
}

if (problems.length > 0) {
    console.error(problems.join('\n'))
    process.exit(1)
}

console.log(`${pages.length} pages checked, ${Object.keys(lowered).length} still over a limit.`)
