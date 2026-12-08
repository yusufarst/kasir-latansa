import { Head, Link } from '@inertiajs/react';
import { ChevronRight, DatabaseBackup, History, type LucideIcon, Ruler, Store, Users, WalletCards } from 'lucide-react';

import { PageBody, PageHeader } from '@/components/app/page-header';
import { useCan } from '@/lib/permissions';
import { index as auditIndex } from '@/routes/admin/audit';
import { index as backupIndex } from '@/routes/admin/backup';
import { edit as outletEdit } from '@/routes/admin/outlet';
import { index as paymentMethodsIndex } from '@/routes/admin/payment-methods';
import { index as unitsIndex } from '@/routes/admin/units';
import { index as usersIndex } from '@/routes/admin/users';

type Section = { action: string; label: string; description: string; href: string; perm: string; icon: LucideIcon };

/** SCR-ADMIN, Pengaturan: a hub of the settings areas the user may open, each only with its permission. */
const SECTIONS: Section[] = [
    {
        action: 'ADM-OUTLET',
        label: 'Outlet & struk',
        description: 'Data outlet, teks struk, dan kebijakan stok minus',
        href: outletEdit.url(),
        perm: 'settings.manage',
        icon: Store,
    },
    {
        action: 'ADM-PAY',
        label: 'Metode pembayaran',
        description: 'Tambah, urutkan, dan nonaktifkan metode non-tunai',
        href: paymentMethodsIndex.url(),
        perm: 'settings.manage',
        icon: WalletCards,
    },
    {
        action: 'ADM-UNITS',
        label: 'Satuan',
        description: 'Satuan barang dan pilihan desimalnya',
        href: unitsIndex.url(),
        perm: 'settings.manage',
        icon: Ruler,
    },
    {
        action: 'ADM-USERS',
        label: 'Pengguna',
        description: 'Akun, peran, outlet, dan kata sandi sementara',
        href: usersIndex.url(),
        perm: 'users.manage',
        icon: Users,
    },
    {
        action: 'ADM-AUDIT',
        label: 'Log aktivitas',
        description: 'Siapa mengubah apa dan kapan',
        href: auditIndex.url(),
        perm: 'audit.view',
        icon: History,
    },
    {
        action: 'ADM-BACKUP',
        label: 'Backup & pemulihan',
        description: 'Salinan database, drive eksternal, dan kunci backup',
        href: backupIndex.url(),
        perm: 'backup.manage',
        icon: DatabaseBackup,
    },
];

export default function AdminIndex() {
    const can = useCan();
    const sections = SECTIONS.filter((s) => can(s.perm));

    return (
        <PageBody width="reading">
            <Head title="Pengaturan" />
            <PageHeader title="Pengaturan" />
            <ul className="divide-y overflow-hidden rounded-[10px] border bg-card">
                {sections.map((s) => (
                    <li key={s.action}>
                        <Link
                            href={s.href}
                            data-action={s.action}
                            className="flex min-h-14 items-center gap-3 px-4 py-3 [@media(hover:hover)]:hover:bg-accent/60"
                        >
                            <span className="flex size-9 shrink-0 items-center justify-center rounded-md bg-secondary text-secondary-foreground">
                                <s.icon className="size-4" aria-hidden />
                            </span>
                            <span className="min-w-0 flex-1">
                                <span className="block font-medium">{s.label}</span>
                                <span className="block text-sm text-muted-foreground">{s.description}</span>
                            </span>
                            <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                        </Link>
                    </li>
                ))}
            </ul>
        </PageBody>
    );
}

AdminIndex.layout = { title: 'Pengaturan' };
