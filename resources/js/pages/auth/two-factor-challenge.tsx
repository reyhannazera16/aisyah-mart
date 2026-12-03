import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

export default function TwoFactorChallenge() {
    const [useRecovery, setUseRecovery] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({ code: '', recovery_code: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post('/two-factor-challenge', { onFinish: () => reset() });
    };

    return (
        <AuthLayout
            title="Verifikasi 2 langkah"
            description={
                useRecovery
                    ? 'Masukkan salah satu kode pemulihan yang Anda simpan.'
                    : 'Buka aplikasi Authenticator di HP Anda lalu masukkan 6 angka yang tampil.'
            }
        >
            <Head title="Verifikasi 2 langkah" />
            <form onSubmit={submit} className="flex flex-col gap-5">
                {useRecovery ? (
                    <div className="grid gap-2">
                        <Label htmlFor="recovery_code">Kode pemulihan</Label>
                        <Input
                            id="recovery_code"
                            autoFocus
                            autoComplete="off"
                            value={data.recovery_code}
                            onChange={(e) => setData('recovery_code', e.target.value)}
                            placeholder="ABCDE-12345"
                        />
                        <InputError message={errors.recovery_code ?? errors.code} />
                    </div>
                ) : (
                    <div className="grid gap-2">
                        <Label htmlFor="code">Kode verifikasi</Label>
                        <Input
                            id="code"
                            autoFocus
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={6}
                            className="text-center text-lg tracking-[0.5em]"
                            value={data.code}
                            onChange={(e) => setData('code', e.target.value.replace(/\D/g, ''))}
                            placeholder="000000"
                        />
                        <InputError message={errors.code} />
                    </div>
                )}
                <Button type="submit" disabled={processing}>
                    {processing && <LoaderCircle className="animate-spin" />}
                    Verifikasi
                </Button>
                <button type="button" className="text-primary text-sm hover:underline" onClick={() => setUseRecovery((v) => !v)}>
                    {useRecovery ? 'Pakai kode dari aplikasi Authenticator' : 'Tidak bisa akses HP? Pakai kode pemulihan'}
                </button>
            </form>
        </AuthLayout>
    );
}
