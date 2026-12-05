import { Head, Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';

import { DataList } from '@/components/app/data-list';
import { ListEmpty, ListNoMatch } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { create, edit, index } from '@/routes/admin/users';

type UserRow = {
    id: number;
    name: string;
    username: string;
    role: 'owner' | 'admin' | 'cashier';
    roleLabel: string;
    isActive: boolean;
    hasPin: boolean;
    needsPin: boolean;
    outlets: string[];
    lastLoginAt: string | null;
};

type Filters = { role: string | null; status: 'active' | 'inactive' | null; nopin: boolean };

type Props = {
    users: { from: number; total: number; data: UserRow[] };
    filters: Filters;
    roles: { value: string; label: string }[];
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring pointer-coarse:h-11 md:text-sm';

function StatusBadge({ active }: { active: boolean }) {
    return active ? (
        <Badge className="border-transparent bg-success-tint text-success">Aktif</Badge>
    ) : (
        <Badge className="border-transparent bg-muted text-muted-foreground">Nonaktif</Badge>
    );
}

function PinCell({ user }: { user: UserRow }) {
    if (!user.needsPin) return <span className="text-muted-foreground">—</span>;
    return user.hasPin ? (
        <span>Ada</span>
    ) : (
        <Badge className="border-transparent bg-warning-tint text-warning">Belum ada</Badge>
    );
}

/** SCR-USERS, Pengguna: accounts with role, outlet, status and PIN state; filters are server-side (USR-FILTER). */
export default function UsersIndex({ users, filters, roles }: Props) {
    const filtered = filters.role !== null || filters.status !== null || filters.nopin;

    const apply = (next: Filters) => {
        const query: Record<string, string> = {};
        if (next.role) query.role = next.role;
        if (next.status) query.status = next.status;
        if (next.nopin) query.nopin = '1';
        router.get(index.url({ query }), {}, { preserveState: true, replace: true });
    };

    const clear = () => apply({ role: null, status: null, nopin: false });

    return (
        <PageBody width="full">
            <Head title="Pengguna" />
            <PageHeader
                title="Pengguna"
                context={`${users.total} pengguna`}
                actions={
                    <Button asChild>
                        <Link href={create.url()} data-action="USR-ADD">
                            <Plus aria-hidden />
                            Tambah pengguna
                        </Link>
                    </Button>
                }
            />

            <div className="mb-4 grid gap-3 sm:grid-cols-[minmax(0,12rem)_minmax(0,12rem)_auto] sm:items-center">
                <select
                    aria-label="Peran"
                    data-action="USR-FILTER"
                    className={selectClass}
                    value={filters.role ?? ''}
                    onChange={(e) => apply({ ...filters, role: e.target.value || null })}
                >
                    <option value="">Semua peran</option>
                    {roles.map((r) => (
                        <option key={r.value} value={r.value}>
                            {r.label}
                        </option>
                    ))}
                </select>
                <select
                    aria-label="Status"
                    data-action="USR-FILTER"
                    className={selectClass}
                    value={filters.status ?? ''}
                    onChange={(e) => apply({ ...filters, status: (e.target.value || null) as Filters['status'] })}
                >
                    <option value="">Semua status</option>
                    <option value="active">Aktif</option>
                    <option value="inactive">Nonaktif</option>
                </select>
                <label data-compact-ok className={cn('flex min-h-11 items-center gap-2 text-sm', 'md:min-h-9')}>
                    <Checkbox
                        data-action="USR-FILTER"
                        checked={filters.nopin}
                        onCheckedChange={(v) => apply({ ...filters, nopin: v === true })}
                        className="size-5"
                    />
                    Tanpa PIN
                </label>
            </div>

            {users.data.length === 0 ? (
                filtered ? (
                    <ListNoMatch filtered action="USR-FILTER" onClear={clear} />
                ) : (
                    <ListEmpty message="Belum ada pengguna." />
                )
            ) : (
                <DataList
                    rows={users.data}
                    from={users.from}
                    rowKey={(u) => u.id}
                    href={(u) => edit.url({ user: u.id })}
                    openAction="USR-OPEN"
                    caption="Daftar pengguna"
                    columns={[
                        {
                            key: 'name',
                            label: 'Nama',
                            cell: (u) => (
                                <span className="block">
                                    {u.name}
                                    <span className="block text-xs font-normal text-muted-foreground">
                                        @{u.username}
                                    </span>
                                </span>
                            ),
                        },
                        { key: 'role', label: 'Peran', cell: (u) => u.roleLabel },
                        { key: 'outlets', label: 'Outlet', cell: (u) => u.outlets.join(', ') },
                        { key: 'status', label: 'Status', cell: (u) => <StatusBadge active={u.isActive} /> },
                        { key: 'pin', label: 'PIN', cell: (u) => <PinCell user={u} /> },
                        {
                            key: 'lastLogin',
                            label: 'Terakhir masuk',
                            cell: (u) => (u.lastLoginAt ? formatDateTime(u.lastLoginAt) : 'Belum pernah'),
                        },
                    ]}
                    phoneRow={(u) => ({
                        title: u.name,
                        secondary: `${u.roleLabel} · @${u.username}`,
                        // One badge on phones: an inactive account first, then a missing approval PIN.
                        figure:
                            u.isActive && u.needsPin && !u.hasPin ? (
                                <Badge className="border-transparent bg-warning-tint text-warning">Belum ada PIN</Badge>
                            ) : (
                                <StatusBadge active={u.isActive} />
                            ),
                    })}
                />
            )}
        </PageBody>
    );
}

UsersIndex.layout = { title: 'Pengguna' };
