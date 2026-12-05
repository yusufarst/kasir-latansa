import { Head } from '@inertiajs/react';

import { ExecutiveHome } from '@/components/reports/executive-home';
import { OperationalHome } from '@/components/reports/operational-home';
import type { ExecutiveProps, OperationalProps } from '@/lib/reports';

/**
 * SCR-HOME, Beranda. The server composes it by role (permissions.json start_pages): the Owner's executive
 * Beranda (W-12) with figures, trend and exceptions, the Admin Operasional's operational Beranda (W-12A)
 * with the day's work queues and next actions. Every figure and queue opens the list or report it counts.
 */
export default function Dashboard(props: ExecutiveProps | OperationalProps) {
    return (
        <>
            <Head title="Beranda" />
            {props.composition === 'operational' ? <OperationalHome data={props} /> : <ExecutiveHome data={props} />}
        </>
    );
}

Dashboard.layout = { title: 'Beranda' };
