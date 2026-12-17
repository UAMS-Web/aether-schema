import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { parse } from 'yaml'

// The `audit` job in ci.yml runs `composer audit` on every pull request and daily (UAMS-Web/statamic-addon-template#25). The same file holds the weekly schedule that adds the full mutation pass (#74). The
// pieces that would silently stop it are the schedule leaving `on:`, the command losing
// `--locked` (so it audits an install nobody made) or `--abandoned=ignore` (so an abandoned
// package fails it), and the job leaving the `CI` aggregate's `needs:`.
const WORKFLOW = parse(readFileSync(join(import.meta.dirname, '..', '.github', 'workflows', 'ci.yml'), 'utf8'))

describe('the composer audit job', () => {
    it('runs on a pull request, on a daily schedule and on a weekly one', () => {
        expect(Object.keys(WORKFLOW.on)).toEqual(expect.arrayContaining(['pull_request', 'schedule']))
        expect(WORKFLOW.on.schedule).toHaveLength(2)
        // Daily: minute, hour, then three wildcards
        expect(WORKFLOW.on.schedule[0].cron).toMatch(/^\d+ \d+ \* \* \*$/)
        // Weekly: minute, hour, two wildcards, then a day of the week
        expect(WORKFLOW.on.schedule[1].cron).toMatch(/^\d+ \d+ \* \* [0-6]$/)
    })

    it('skips the full mutation pass on the daily schedule alone', () => {
        const [daily] = WORKFLOW.on.schedule
        const call = WORKFLOW.jobs.checks.with

        // Every other event, the weekly schedule included, differs from the daily cron and so mutates
        expect(call.mutate).toBe("${{ github.event.schedule != '" + daily.cron + "' }}")
        // With `mutate` off the chain skips the annotation audit too, unless it is asked for
        expect(call['mutate-ignore']).toBe(true)
    })

    it('audits the lock file and leaves abandoned packages out', () => {
        const commands = WORKFLOW.jobs.audit.steps.map((step) => step.run).filter(Boolean)

        expect(commands).toEqual(['composer audit --locked --abandoned=ignore'])
    })

    it('keeps the name the required-checks list is built from', () => {
        expect(WORKFLOW.jobs.audit.name).toBe('Composer audit (locked packages)')
    })

    it('is one of the jobs the CI aggregate waits for', () => {
        expect(WORKFLOW.jobs.ci.needs).toContain('audit')
    })
})
