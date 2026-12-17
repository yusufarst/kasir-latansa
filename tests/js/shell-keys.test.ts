// SHELL-KEY-F2 and SHELL-KEY-CTRL-ENTER: the key decision (the DOM binding is covered by E2E-POS-02).
import { describe, expect, it } from 'vitest';

import { isLockedForTwoFactor } from '@/lib/shell';
import { COMMIT_ACTIONS, type KeyLike, shellKey } from '@/lib/shell-keys';

const key = (k: string, extra: Partial<KeyLike> = {}): KeyLike => ({
    key: k,
    ctrlKey: false,
    metaKey: false,
    altKey: false,
    shiftKey: false,
    repeat: false,
    ...extra,
});
const idle = { dialogOpen: false, commitInFlight: false };

describe('shell keys', () => {
    it('F2 focuses the scan field unless a dialog is open or a modifier is held', () => {
        expect(shellKey(key('F2'), idle)).toBe('focus-scan');
        expect(shellKey(key('F2'), { ...idle, dialogOpen: true })).toBeNull();
        expect(shellKey(key('F2', { ctrlKey: true }), idle)).toBeNull();
        expect(shellKey(key('F2', { shiftKey: true }), idle)).toBeNull();
    });

    it('Ctrl+Enter and Cmd+Enter commit once per press, never while a commit is in flight', () => {
        expect(shellKey(key('Enter', { ctrlKey: true }), idle)).toBe('commit');
        expect(shellKey(key('Enter', { metaKey: true }), { ...idle, dialogOpen: true })).toBe('commit');
        expect(shellKey(key('Enter', { ctrlKey: true, repeat: true }), idle)).toBeNull();
        expect(shellKey(key('Enter', { ctrlKey: true }), { ...idle, commitInFlight: true })).toBeNull();
        expect(shellKey(key('Enter'), idle)).toBeNull();
        expect(shellKey(key('Enter', { ctrlKey: true, altKey: true }), idle)).toBeNull();
    });

    it('ignores keys during IME composition and unrelated keys', () => {
        expect(shellKey(key('F2', { isComposing: true }), idle)).toBeNull();
        expect(shellKey(key('F3'), idle)).toBeNull();
    });

    it('lists only commit actions that exist in the contract', async () => {
        const { readFileSync } = await import('node:fs');
        const ids = new Set(
            (JSON.parse(readFileSync('contracts/actions.json', 'utf8')) as { actions: { id: string }[] }).actions.map(
                (a) => a.id,
            ),
        );
        expect(COMMIT_ACTIONS.filter((id) => !ids.has(id))).toEqual([]);
    });
});

describe('isLockedForTwoFactor (KASIR-F17-302)', () => {
    it('locks navigation, account tabs, and search while keeping security and logout unlocked', () => {
        for (const action of [
            'SHELL-NAV-HOME',
            'SHELL-NAV-SALES',
            'SHELL-BOTTOM-NAV',
            'CMDK-OPEN',
            'SHELL-PROFILE',
            'SHELL-PIN',
            'SHELL-DEVICE',
            'ACC-NAV-PASSWORD',
        ]) {
            expect(isLockedForTwoFactor(true, action)).toBe(true);
            expect(isLockedForTwoFactor(false, action)).toBe(false);
        }

        for (const allowed of ['ACC-NAV-2FA', 'SHELL-ACCOUNT-MENU', 'SHELL-LOGOUT']) {
            expect(isLockedForTwoFactor(true, allowed)).toBe(false);
            expect(isLockedForTwoFactor(false, allowed)).toBe(false);
        }
    });
});
