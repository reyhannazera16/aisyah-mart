import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useAppearance, type Appearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';
import { Check, Monitor, Moon, Sun } from 'lucide-react';
import { HTMLAttributes } from 'react';

const options: { value: Appearance; label: string; icon: typeof Sun }[] = [
    { value: 'light', label: 'Terang', icon: Sun },
    { value: 'dark', label: 'Gelap', icon: Moon },
    { value: 'system', label: 'Ikuti perangkat', icon: Monitor },
];

/** Pengalih tema di header (terang bawaan, gelap, atau ikuti perangkat). */
export default function AppearanceToggleDropdown({ className = '', ...props }: HTMLAttributes<HTMLDivElement>) {
    const { appearance, updateAppearance } = useAppearance();
    const Current = options.find((o) => o.value === appearance)?.icon ?? Sun;

    return (
        <div className={className} {...props}>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button variant="ghost" size="icon" className="size-9 rounded-md" title="Tema tampilan">
                        <Current className="size-5" />
                        <span className="sr-only">Ganti tema</span>
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-44">
                    {options.map(({ value, label, icon: Icon }) => (
                        <DropdownMenuItem key={value} onClick={() => updateAppearance(value)}>
                            <Icon className="mr-2 size-4" />
                            {label}
                            <Check className={cn('ml-auto size-4', appearance === value ? 'opacity-100' : 'opacity-0')} />
                        </DropdownMenuItem>
                    ))}
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}
