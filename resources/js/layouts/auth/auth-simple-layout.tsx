import { FlashToaster } from '@/components/flash-toaster';
import { BarChart3, PackageCheck, ShieldCheck, Store } from 'lucide-react';

interface AuthLayoutProps {
    children: React.ReactNode;
    name?: string;
    title?: string;
    description?: string;
}

const points = [
    { icon: PackageCheck, title: 'Stok selalu sinkron', text: 'Setiap barang masuk & keluar tercatat di kartu stok.' },
    { icon: BarChart3, title: 'HPP & laba otomatis', text: 'Omzet, modal, dan keuntungan bersih terlihat jelas.' },
    { icon: ShieldCheck, title: 'Aman & teraudit', text: 'Hak akses per peran dan jejak audit setiap perubahan.' },
];

export default function AuthSimpleLayout({ children, title, description }: AuthLayoutProps) {
    return (
        <div className="bg-background grid min-h-svh lg:grid-cols-[1fr_1.1fr]">
            <div className="flex flex-col justify-center px-6 py-10 sm:px-12">
                <div className="mx-auto w-full max-w-sm">
                    <div className="mb-8 flex items-center gap-2.5">
                        <div className="bg-primary text-primary-foreground flex size-9 items-center justify-center rounded-lg">
                            <Store className="size-5" />
                        </div>
                        <div className="leading-tight">
                            <div className="font-semibold">Aisyah Mart</div>
                            <div className="text-muted-foreground text-xs">Business Management System</div>
                        </div>
                    </div>
                    <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
                    {description && <p className="text-muted-foreground mt-1.5 text-sm">{description}</p>}
                    <div className="mt-8">{children}</div>
                </div>
            </div>
            <div className="relative hidden overflow-hidden border-l bg-[linear-gradient(160deg,hsl(221_83%_53%),hsl(224_76%_38%))] lg:flex lg:flex-col lg:justify-end">
                <div className="absolute inset-0 [background-image:radial-gradient(white_1px,transparent_1px)] [background-size:22px_22px] opacity-[0.08]" />
                <div className="relative p-12 text-white">
                    <p className="max-w-md text-3xl leading-tight font-semibold">Kelola penjualan, stok, dan keuangan dalam satu tempat.</p>
                    <div className="mt-10 grid gap-5">
                        {points.map((p) => (
                            <div key={p.title} className="flex items-start gap-3">
                                <div className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-white/15">
                                    <p.icon className="size-4.5" />
                                </div>
                                <div>
                                    <div className="font-medium">{p.title}</div>
                                    <div className="text-sm text-white/75">{p.text}</div>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
            <FlashToaster />
        </div>
    );
}
