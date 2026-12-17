// KASIR-NEW-06: no job that holds a write token runs third-party code (npm, npx, composer, Playwright,
// setup-node and the like); a job that does is read-only. Checked over every workflow, with a small reader for
// the indentation-based job and permissions blocks GitHub Actions uses (no YAML library in the project).
import { execFileSync } from 'node:child_process';
import { chmodSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

const root = fileURLToPath(new URL('../../', import.meta.url));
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

describe('smoke and release revision extraction (KASIR-F17-001)', () => {
    const files = readdirSync(dir).filter((f) => f.endsWith('.yml') || f.endsWith('.yaml'));
    const jqFilter = '.config.Labels["org.opencontainers.image.revision"] // empty';

    it.each(files)('%s: never uses the spaceless sed revision pattern', (file) => {
        const text = readFileSync(join(dir, file), 'utf8');
        expect(text).not.toContain('"org.opencontainers.image.revision":"');
    });

    it('smoke.yml and release.yml read the revision label with jq and validate 40 hex', () => {
        for (const file of ['smoke.yml', 'release.yml']) {
            const text = readFileSync(join(dir, file), 'utf8');
            expect(text).toContain(`jq -r '${jqFilter}'`);
            expect(text).toContain('^[0-9a-f]{40}$');
            expect(text).not.toMatch(/sed\b[^\n]*org\\?\.opencontainers\\?\.image\\?\.revision/);
        }
    });

    it('extracts revision from indented and compact JSON without reading history LABEL entries', () => {
        const expectedSha = 'a0e1f710123456789abcdef0123456789abcdef0';
        const decoySha = '1111111111111111111111111111111111111111';
        const payload = {
            history: [{ created_by: `LABEL org.opencontainers.image.revision=${decoySha}` }],
            config: {
                Labels: {
                    'org.opencontainers.image.revision': expectedSha,
                },
            },
        };

        const indentedOut = execFileSync('jq', ['-r', jqFilter], {
            input: JSON.stringify(payload, null, 2),
            encoding: 'utf8',
        }).trim();
        expect(indentedOut).toBe(expectedSha);

        const compactOut = execFileSync('jq', ['-r', jqFilter], {
            input: JSON.stringify(payload),
            encoding: 'utf8',
        }).trim();
        expect(compactOut).toBe(expectedSha);

        const missingOut = execFileSync('jq', ['-r', jqFilter], {
            input: JSON.stringify({
                history: [{ created_by: `LABEL org.opencontainers.image.revision=${decoySha}` }],
                config: { Labels: {} },
            }),
            encoding: 'utf8',
        }).trim();
        expect(missingOut).toBe('');
    });
});

function withStubBin(fn: (env: NodeJS.ProcessEnv) => void): void {
    const tmpBin = mkdtempSync(join(tmpdir(), 'kasir-smoke-test-'));
    try {
        const curlStub = [
            '#!/bin/sh',
            'hdr=""',
            'fmt=""',
            'url=""',
            'out=""',
            'while [ "$#" -gt 0 ]; do',
            '  case "$1" in',
            '    -D) hdr="$2"; shift 2 ;;',
            '    -w) fmt="$2"; shift 2 ;;',
            '    -o) out="$2"; shift 2 ;;',
            '    -K|--max-time|--connect-to) shift 2 ;;',
            '    *) url="$1"; shift ;;',
            '  esac',
            'done',
            'if [ -n "$hdr" ] && [ -n "${STUB_HDR:-}" ]; then',
            '  printf "%s\\r\\n" "$STUB_HDR" > "$hdr"',
            'fi',
            'code="${STUB_CODE:-200}"',
            'case "$url" in',
            '  http://*)',
            '    if [ "$fmt" = "%{http_code} %{redirect_url}" ]; then',
            '      printf "301 %s" "${STUB_REDIRECT:-https://kasir.latansajogja.co.id/}"',
            '    fi',
            '    ;;',
            '  */up)',
            '    if [ -n "${STUB_UP_ONCE_503:-}" ] && [ ! -e "$STUB_UP_ONCE_503" ]; then',
            '      : > "$STUB_UP_ONCE_503"',
            '      code=503',
            '    fi',
            '    case "$fmt" in',
            '      "%{http_code}") printf "%s" "$code" ;;',
            '      "%{redirect_url}") printf "%s" "${STUB_REDIRECT:-}" ;;',
            '    esac',
            '    ;;',
            '  */version)',
            '    if [ -n "${STUB_VERSION_LOG:-}" ]; then',
            '      printf "hit\\n" >> "$STUB_VERSION_LOG"',
            '    fi',
            '    if [ -n "${STUB_VERSION_BODY:-}" ] && [ -z "$fmt" ]; then',
            '      printf "%s" "$STUB_VERSION_BODY"',
            '    fi',
            '    case "$fmt" in',
            '      "%{http_code}") printf "%s" "$code" ;;',
            '      "%{redirect_url}") printf "%s" "${STUB_REDIRECT:-}" ;;',
            '    esac',
            '    ;;',
            '  *)',
            '    if [ -n "$out" ]; then printf "<html><div id=\\"app\\"></div></html>" > "$out"; fi',
            '    case "$fmt" in',
            '      "%{http_code}") printf "%s" "$code" ;;',
            '      "%{redirect_url}") printf "%s" "${STUB_REDIRECT:-}" ;;',
            '    esac',
            '    ;;',
            'esac',
            '[ "${STUB_CURL_EXIT:-0}" -eq 0 ]',
            '',
        ].join('\n');
        const opensslStub = [
            '#!/bin/sh',
            'for arg in "$@"; do',
            '  if [ "$arg" = "x509" ]; then',
            '    echo "notAfter=Dec 31 23:59:59 2099 GMT"',
            '    exit 0',
            '  fi',
            'done',
            'exit 0',
            '',
        ].join('\n');
        writeFileSync(join(tmpBin, 'curl'), curlStub, 'utf8');
        writeFileSync(join(tmpBin, 'openssl'), opensslStub, 'utf8');
        chmodSync(join(tmpBin, 'curl'), 0o755);
        chmodSync(join(tmpBin, 'openssl'), 0o755);
        fn({ ...process.env, PATH: `${tmpBin}:${process.env.PATH ?? ''}` });
    } finally {
        rmSync(tmpBin, { recursive: true, force: true });
    }
}

describe('sibling G-08 and smoke deadline (KASIR-F17-002, KASIR-F17-003, KASIR-F17-004)', () => {
    it('smoke.yml removes SIBLING_DEPLOYED=false and delegates G-08 to smoke.sh sibling', () => {
        const smokeYml = readFileSync(join(dir, 'smoke.yml'), 'utf8');
        expect(smokeYml).not.toContain('SIBLING_DEPLOYED');
        expect(smokeYml).toContain('sh scripts/smoke.sh sibling');
    });

    it('scripts/smoke.sh uses a single shared deadline without resetting waited', () => {
        const smokeSh = readFileSync(join(root, 'scripts/smoke.sh'), 'utf8');
        expect(smokeSh).toContain('deadline=$(( $(date +%s) + wait ))');
        expect(smokeSh).not.toContain('waited=0');
    });

    it('smoke.sh sibling accepts 200 and 401+Basic, and rejects 401 without Basic, 503, and timeout', () => {
        withStubBin((baseEnv) => {
            const ok200 = execFileSync('sh', ['scripts/smoke.sh', 'sibling'], {
                cwd: root,
                env: { ...baseEnv, STUB_CODE: '200' },
                encoding: 'utf8',
            });
            expect(ok200).toContain('PASS G-08');

            const okBasic = execFileSync('sh', ['scripts/smoke.sh', 'sibling'], {
                cwd: root,
                env: { ...baseEnv, STUB_CODE: '401', STUB_HDR: 'WWW-Authenticate: Basic realm="Latansa"' },
                encoding: 'utf8',
            });
            expect(okBasic).toContain('PASS G-08 edge');
            expect(okBasic).toContain('NOT VERIFIED');

            for (const envCase of [
                { STUB_CODE: '401', STUB_HDR: '' },
                { STUB_CODE: '503', STUB_HDR: '' },
                { STUB_CODE: '000', STUB_HDR: '', STUB_CURL_EXIT: '28' },
            ]) {
                let failed = false;
                try {
                    execFileSync('sh', ['scripts/smoke.sh', 'sibling'], {
                        cwd: root,
                        env: { ...baseEnv, ...envCase },
                        encoding: 'utf8',
                    });
                } catch (err) {
                    failed = true;
                    const out = String((err as { stdout?: string; stderr?: string }).stdout ?? '');
                    expect(out).toContain('FAIL G-08');
                }
                expect(failed).toBe(true);
            }
        });
    });

    it('smoke.sh edge reports /version NOT VERIFIED under Basic Auth and enforces one deadline on 503', () => {
        withStubBin((baseEnv) => {
            const edgeBasic = execFileSync('sh', ['scripts/smoke.sh', 'edge'], {
                cwd: root,
                env: {
                    ...baseEnv,
                    STUB_CODE: '401',
                    STUB_HDR: 'WWW-Authenticate: Basic realm="Latansa"',
                    SMOKE_WAIT: '0',
                },
                encoding: 'utf8',
            });
            expect(edgeBasic).toContain('NOT VERIFIED: /version');
            expect(edgeBasic).toContain(
                'smoke edge: passed (edge only; /version NOT VERIFIED while Basic Auth is active)',
            );

            const started = Date.now();
            let failed = false;
            let output = '';
            try {
                execFileSync('sh', ['scripts/smoke.sh', 'edge'], {
                    cwd: root,
                    env: {
                        ...baseEnv,
                        STUB_CODE: '503',
                        STUB_HDR: '',
                        SMOKE_WAIT: '1',
                        EXPECT_VERSION: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
                    },
                    encoding: 'utf8',
                });
            } catch (err) {
                failed = true;
                output = String((err as { stdout?: string }).stdout ?? '');
            }
            const elapsedMs = Date.now() - started;
            expect(failed).toBe(true);
            expect(output).toContain('smoke edge: FAILED');
            expect(elapsedMs).toBeLessThan(10000);
        });
    });

    it('shares one deadline sequentially between wait_for and /version polling (KASIR-F17-004)', () => {
        withStubBin((baseEnv) => {
            const stateDir = mkdtempSync(join(tmpdir(), 'kasir-smoke-seq-'));
            try {
                const upMarker = join(stateDir, 'up-seen');
                const versionLog = join(stateDir, 'version-hits');
                const started = Date.now();
                let failed = false;
                let output = '';
                try {
                    execFileSync('sh', ['scripts/smoke.sh', 'app'], {
                        cwd: root,
                        env: {
                            ...baseEnv,
                            SMOKE_WAIT: '3',
                            EXPECT_VERSION: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
                            STUB_UP_ONCE_503: upMarker,
                            STUB_VERSION_LOG: versionLog,
                            STUB_VERSION_BODY: '{"version":"0000000000000000000000000000000000000000"}',
                            STUB_HDR:
                                'strict-transport-security: max-age=31536000\r\nset-cookie: kasir_latansa_session=abc; secure; httponly; samesite=lax',
                            STUB_REDIRECT: 'https://kasir.latansajogja.co.id/login',
                        },
                        encoding: 'utf8',
                    });
                } catch (err) {
                    failed = true;
                    output = String((err as { stdout?: string }).stdout ?? '');
                }
                const elapsedMs = Date.now() - started;
                const versionHits = readFileSync(versionLog, 'utf8').trim().split('\n').filter(Boolean).length;
                expect(failed).toBe(true);
                expect(output).toContain('waiting: /up answered 503');
                expect(output).toContain('FAIL /version is the released SHA');
                expect(versionHits).toBeLessThanOrEqual(2);
                expect(elapsedMs).toBeLessThan(5500);
            } finally {
                rmSync(stateDir, { recursive: true, force: true });
            }
        });
    });
});
