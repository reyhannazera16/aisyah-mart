import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { Store } from 'lucide-react';

export default function AppLogo() {
    const { business } = usePage<SharedData>().props;
    return (
        <>
            <div className="bg-primary text-primary-foreground flex aspect-square size-8 items-center justify-center rounded-lg">
                <Store className="size-4.5" />
            </div>
            <div className="ml-1 grid flex-1 text-left text-sm leading-tight">
                <span className="truncate font-semibold">{business?.name ?? 'Aisyah Mart'}</span>
                <span className="text-muted-foreground truncate text-xs">Business Management</span>
            </div>
        </>
    );
}
