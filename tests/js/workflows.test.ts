// KASIR-NEW-06: no job that holds a write token runs third-party code (npm, npx, composer, Playwright,
// setup-node and the like); a job that does is read-only. Checked over every workflow, with a small reader for
// the indentation-based job and permissions blocks GitHub Actions uses (no YAML library in the project).
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

const root = new URL('../../', import.meta.url).pathname;
const dir = join(root, '.github/workflows');

const THIRD_PARTY = /\b(npm|npx|yarn|pnpm|composer|pip|playwright)\b|actions\/setup-node|shivammathur\/setup-php/;

type Job = { name: string; permissions: Record<string, string> | string | null; body: string };

/** The permissions block that starts at `lines[at]` (indent `indent`), as key → value or a single scope. */
function permissionsAt(lines: string[], at: number, indent: number): Record<string, string> | string {
    const inline = lines[at].trim().replace(/^permissions:\s*/, '');
    if (inline !== '') {
        return inline;
    }
    const out: Record<string, string> = {};
    for (let i = at + 1; i < lines.length; i++) {
        const match = lines[i].match(/^(\s*)([\w-]+):\s*(\S+)/);
        if (lines[i].trim() === '' || lines[i].trim().startsWith('#')) {
            continue;
        }
        if (!match || match[1].length <= indent) {
            break;
        }
        out[match[2]] = match[3];
    }

    return out;
}

function readWorkflow(text: string): { top: Record<string, string> | string | null; jobs: Job[] } {
    const lines = text.split('\n');
    let top: Record<string, string> | string | null = null;
    const jobs: Job[] = [];
    let inJobs = false;
    let current: Job | null = null;
    lines.forEach((line, i) => {
        if (/^permissions:/.test(line)) {
            top = permissionsAt(lines, i, 0);
        }
        if (/^jobs:\s*$/.test(line)) {
            inJobs = true;

            return;
        }
        if (/^\S/.test(line) && !line.startsWith('#')) {
            inJobs = /^jobs:/.test(line);
        }
        if (!inJobs) {
            return;
        }
        const job = line.match(/^ {2}([\w-]+):\s*$/);
        if (job) {
            current = { name: job[1], permissions: null, body: '' };
            jobs.push(current);

            return;
        }
        if (current === null) {
            return;
        }
        const job2 = current as Job;
        if (/^ {4}permissions:/.test(line)) {
            job2.permissions = permissionsAt(lines, i, 4);
        }
        if (!line.trim().startsWith('#')) {
            job2.body += line.replace(/\s#.*$/, '') + '\n';
        }
    });

    return { top, jobs };
}

function writes(permissions: Record<string, string> | string | null): boolean {
    if (permissions === null) {
        return true; // GitHub's default token may write: a job must say what it needs
    }
    if (typeof permissions === 'string') {
        return permissions !== 'read-all' && permissions !== '{}';
    }

    return Object.values(permissions).some((v) => v === 'write');
}

describe('workflow tokens (KASIR-NEW-06)', () => {
    const files = readdirSync(dir).filter((f) => f.endsWith('.yml') || f.endsWith('.yaml'));

    it('reads every workflow and its jobs', () => {
        expect(files).toEqual(expect.arrayContaining(['ci.yml', 'release.yml']));
        const release = readWorkflow(readFileSync(join(dir, 'release.yml'), 'utf8'));
        expect(release.jobs.map((j) => j.name)).toEqual(['build', 'publish']);
    });

    it.each(files)('%s: a job holding a write token runs no third-party code', (file) => {
        const { top, jobs } = readWorkflow(readFileSync(join(dir, file), 'utf8'));
        expect(jobs.length).toBeGreaterThan(0);
        for (const job of jobs) {
            const permissions = job.permissions ?? top;
            if (writes(permissions)) {
                expect(job.body, `${file} ${job.name} holds a write token`).not.toMatch(THIRD_PARTY);
            }
        }
    });

    it('flags a job that installs packages while it may write', () => {
        const bad = readWorkflow(
            [
                'permissions:',
                '  contents: read',
                'jobs:',
                '  release:',
                '    permissions:',
                '      packages: write',
                '    steps:',
                '      - run: npm ci',
                '',
            ].join('\n'),
        );
        expect(writes(bad.jobs[0].permissions)).toBe(true);
        expect(bad.jobs[0].body).toMatch(THIRD_PARTY);
        const good = readWorkflow(
            ['permissions: read-all', 'jobs:', '  build:', '    steps:', '      - run: npm ci', ''].join('\n'),
        );
        expect(writes(good.jobs[0].permissions ?? good.top)).toBe(false);
    });
});
