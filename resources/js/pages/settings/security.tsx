import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { relativeTime } from '@/lib/format';
import { Head, useForm } from '@inertiajs/react';
import { CheckCircle2, LoaderCircle, Monitor, ShieldCheck, Smartphone } from 'lucide-react';
import { FormEvent } from 'react';

interface Props {
    two_factor: { enabled: boolean; setup_qr: string | null; setup_secret: string | null; recovery_codes: string[] | null };
    sessions: { id: string; ip_address: string | null; user_agent: string | null; last_activity: string; is_current: boolean }[];
}

const device = (ua: string | null) => {
    if (!ua) return { label: 'Perangkat tidak dikenal', mobile: false };
    const mobile = /Mobile|Android|iPhone/i.test(ua);
    const browser = /Edg\//.test(ua)
        ? 'Edge'
        : /Chrome\//.test(ua)
          ? 'Chrome'
          : /Firefox\//.test(ua)
            ? 'Firefox'
            : /Safari\//.test(ua)
              ? 'Safari'
              : 'Browser';
    const os = /Windows/.test(ua)
        ? 'Windows'
        : /Android/.test(ua)
          ? 'Android'
          : /iPhone|iPad/.test(ua)
            ? 'iOS'
            : /Mac OS/.test(ua)
              ? 'macOS'
              : /Linux/.test(ua)
                ? 'Linux'
                : '';
    return { label: `${browser}${os ? ' di ' + os : ''}`, mobile };
};

export default function Security({ two_factor, sessions }: Props) {
    const start = useForm({ password: '' });
    const confirm = useForm({ code: '' });
    const disable = useForm({ password: '' });
    const others = useForm({ password: '' });

    const submit =
        (f: typeof start | typeof disable | typeof others, url: string, method: 'post' | 'delete' = 'post') =>
        (e: FormEvent) => {
            e.preventDefault();
            f[method](url, { preserveScroll: true, onSuccess: () => f.reset() });
        };

    return (
        <AppLayout breadcrumbs={[{ title: 'Keamanan akun', href: '/settings/security' }]}>
            <Head title="Keamanan akun" />
            <SettingsLayout>
                <div className="space-y-8">
                    <section className="space-y-4">
                        <HeadingSmall
                            title="Verifikasi 2 langkah (2FA)"
                            description="Selain password, login juga meminta kode 6 angka dari aplikasi Authenticator di HP."
                        />
                        {two_factor.enabled ? (
                            <div className="space-y-4">
                                <div className="bg-success/10 text-success flex items-center gap-2 rounded-lg p-3 text-sm">
                                    <ShieldCheck className="size-4" /> 2FA aktif untuk akun Anda.
                                </div>
                                {two_factor.recovery_codes && (
                                    <div className="rounded-lg border p-4">
                                        <p className="mb-2 text-sm font-medium">
                                            Kode pemulihan — simpan di tempat aman. Setiap kode hanya bisa dipakai sekali.
                                        </p>
                                        <div className="bg-muted grid grid-cols-2 gap-1 rounded p-3 font-mono text-sm">
                                            {two_factor.recovery_codes.map((c) => (
                                                <span key={c}>{c}</span>
                                            ))}
                                        </div>
                                    </div>
                                )}
                                <form onSubmit={submit(disable, '/settings/security/2fa', 'delete')} className="flex flex-wrap items-end gap-2">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="pw-disable">Password untuk mematikan 2FA</Label>
                                        <Input
                                            id="pw-disable"
                                            type="password"
                                            className="h-9 w-64"
                                            value={disable.data.password}
                                            onChange={(e) => disable.setData('password', e.target.value)}
                                        />
                                        <InputError message={disable.errors.password} />
                                    </div>
                                    <Button variant="outline" className="text-destructive" disabled={disable.processing}>
                                        Matikan 2FA
                                    </Button>
                                </form>
                            </div>
                        ) : two_factor.setup_qr ? (
                            <div className="grid gap-4 rounded-lg border p-4 sm:grid-cols-[200px_1fr]">
                                <div className="rounded bg-white p-2" dangerouslySetInnerHTML={{ __html: two_factor.setup_qr }} />
                                <div className="space-y-3 text-sm">
                                    <ol className="text-muted-foreground list-decimal space-y-1 pl-4">
                                        <li>Instal Google Authenticator / Microsoft Authenticator di HP.</li>
                                        <li>Pindai QR code di samping (atau masukkan kode manual).</li>
                                        <li>Ketik 6 angka yang muncul di aplikasi.</li>
                                    </ol>
                                    <p className="font-mono text-xs break-all">Kode manual: {two_factor.setup_secret}</p>
                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            confirm.post('/settings/security/2fa/confirm', { preserveScroll: true });
                                        }}
                                        className="flex items-end gap-2"
                                    >
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="code">Kode 6 angka</Label>
                                            <Input
                                                id="code"
                                                inputMode="numeric"
                                                maxLength={6}
                                                className="h-9 w-40 tracking-widest"
                                                value={confirm.data.code}
                                                onChange={(e) => confirm.setData('code', e.target.value.replace(/\D/g, ''))}
                                            />
                                            <InputError message={confirm.errors.code} />
                                        </div>
                                        <Button disabled={confirm.processing}>
                                            {confirm.processing && <LoaderCircle className="animate-spin" />} Aktifkan
                                        </Button>
                                    </form>
                                </div>
                            </div>
                        ) : (
                            <form onSubmit={submit(start, '/settings/security/2fa/start')} className="flex flex-wrap items-end gap-2">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="pw-start">Masukkan password untuk memulai</Label>
                                    <Input
                                        id="pw-start"
                                        type="password"
                                        className="h-9 w-64"
                                        value={start.data.password}
                                        onChange={(e) => start.setData('password', e.target.value)}
                                    />
                                    <InputError message={start.errors.password} />
                                </div>
                                <Button disabled={start.processing}>Aktifkan 2FA</Button>
                            </form>
                        )}
                    </section>

                    <section className="space-y-4">
                        <HeadingSmall
                            title="Perangkat yang sedang login"
                            description="Jika ada perangkat yang tidak Anda kenali, keluarkan semua perangkat lain lalu ganti password."
                        />
                        <ul className="divide-y rounded-lg border">
                            {sessions.map((s) => {
                                const d = device(s.user_agent);
                                return (
                                    <li key={s.id} className="flex items-center gap-3 p-3">
                                        {d.mobile ? (
                                            <Smartphone className="text-muted-foreground size-5" />
                                        ) : (
                                            <Monitor className="text-muted-foreground size-5" />
                                        )}
                                        <div className="flex-1 text-sm">
                                            <div className="font-medium">{d.label}</div>
                                            <div className="text-muted-foreground text-xs">
                                                {s.ip_address} · aktif {relativeTime(s.last_activity)}
                                            </div>
                                        </div>
                                        {s.is_current && (
                                            <span className="text-success flex items-center gap-1 text-xs">
                                                <CheckCircle2 className="size-3.5" /> Perangkat ini
                                            </span>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                        <form onSubmit={submit(others, '/settings/security/logout-others')} className="flex flex-wrap items-end gap-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="pw-others">Password</Label>
                                <Input
                                    id="pw-others"
                                    type="password"
                                    className="h-9 w-64"
                                    value={others.data.password}
                                    onChange={(e) => others.setData('password', e.target.value)}
                                />
                                <InputError message={others.errors.password} />
                            </div>
                            <Button variant="outline" disabled={others.processing}>
                                Keluarkan semua perangkat lain
                            </Button>
                        </form>
                    </section>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
