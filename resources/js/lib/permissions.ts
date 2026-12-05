import { usePage } from '@inertiajs/react';

/**
 * Evaluates a contract permission string ("a|b" any of, "a+b" all of) against the shared
 * effective permissions, so the UI hides what the server would refuse (COMMON-STANDARD §3.6).
 * The server remains the control.
 */
export function allows(permissions: readonly string[], expression: string): boolean {
    if (expression === 'auth') return true;
    return expression.split('|').some((alt) => alt.split('+').every((term) => permissions.includes(term)));
}

export function useCan(): (expression: string) => boolean {
    const { auth } = usePage().props;
    return (expression: string) => auth.user !== null && allows(auth.permissions, expression);
}
