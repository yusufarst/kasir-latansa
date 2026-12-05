import { Head, Link } from '@inertiajs/react';

import { BrandLockup } from '@/components/app/brand';
import { Button } from '@/components/ui/button';
import { landing, login } from '@/routes';

type Props = { status: number; busy?: boolean; retryAfter?: number | null; reference?: string | null };

const COPY: Record<number, { title: string; body: string }> = {
    403: { title: 'Anda tidak punya akses ke halaman ini.', body: 'Bila Anda memerlukannya, hubungi Owner.' },
    404: {
        title: 'Halaman atau data tidak ditemukan.',
        body: 'Alamatnya mungkin salah, atau datanya sudah tidak ada.',
    },
    419: { title: 'Sesi berakhir.', body: 'Muat ulang halaman, lalu masuk lagi.' },
    429: { title: 'Terlalu banyak percobaan.', body: 'Tunggu sebentar, lalu coba lagi.' },
    500: {
        title: 'Terjadi kesalahan di server.',
        body: 'Coba lagi. Bila masih terjadi, sampaikan kode referensi kepada Owner.',
    },
    503: { title: 'Aplikasi sedang diperbarui.', body: 'Coba lagi sebentar.' },
};

/** SCR-ERROR: 403, 404, 419, 429, 500 and 503, each with its next step (ERR-HOME, ERR-RELOAD, ERR-LOGIN). */
export default function ErrorPage({ status, busy = false, retryAfter, reference }: Props) {
    const copy =
        status === 503 && busy
            ? { title: 'Sistem sedang sibuk.', body: 'Coba lagi sebentar.' }
            : (COPY[status] ?? COPY[500]);
    const body = status === 429 && retryAfter ? `Coba lagi dalam ${retryAfter} detik.` : copy.body;
    const goHome = status === 403 || status === 404;
    const reload = status === 419 || status >= 500 || status === 429;

    return (
        <div className="flex min-h-dvh flex-col bg-background px-4 py-6 md:px-8">
            <Head title={copy.title.replace(/\.$/, '')} />
            <header>
                <BrandLockup height={32} />
            </header>
            <main
                id="main"
                className="mx-auto flex w-full max-w-[480px] flex-1 flex-col items-center justify-center text-center"
            >
                <p className="text-caption tabular font-medium text-muted-foreground">Kode {status}</p>
                <h1 className="text-title-page mt-1">{copy.title}</h1>
                <p className="mt-2 text-muted-foreground">{body}</p>
                <div className="mt-6 flex w-full flex-col gap-2 sm:w-auto sm:flex-row">
                    {goHome && (
                        <Button asChild size="lg">
                            <Link href={landing.url()} data-action="ERR-HOME">
                                Ke halaman awal
                            </Link>
                        </Button>
                    )}
                    {reload && (
                        <Button size="lg" data-action="ERR-RELOAD" onClick={() => window.location.reload()}>
                            Muat ulang
                        </Button>
                    )}
                    {status === 419 && (
                        <Button asChild size="lg" variant="outline">
                            <a href={login.url()} data-action="ERR-LOGIN">
                                Masuk lagi
                            </a>
                        </Button>
                    )}
                </div>
                {reference && (
                    <p className="text-caption mt-6 text-muted-foreground">
                        Kode referensi: <span className="font-mono select-all">{reference}</span>
                    </p>
                )}
            </main>
        </div>
    );
}
