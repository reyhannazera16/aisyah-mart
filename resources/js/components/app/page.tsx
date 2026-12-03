import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { type Option, type Paginated } from '@/types';
import { Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, HelpCircle, Inbox, LoaderCircle, Search, X } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';

export function PageHeader({
    title,
    description,
    actions,
    icon: Icon,
}: {
    title: string;
    description?: ReactNode;
    actions?: ReactNode;
    icon?: React.ElementType;
}) {
    return (
        <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
            <div className="flex min-w-0 shrink-0 items-start gap-3 lg:max-w-[50%]">
                {Icon && (
                    <div className="bg-accent text-accent-foreground hidden size-10 shrink-0 items-center justify-center rounded-lg sm:flex">
                        <Icon className="size-5" />
                    </div>
                )}
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold tracking-tight md:text-2xl">{title}</h1>
                    {description && <p className="text-muted-foreground mt-0.5 max-w-3xl text-sm">{description}</p>}
                </div>
            </div>
            {actions && <div className="flex min-w-0 flex-wrap items-center gap-2 lg:justify-end">{actions}</div>}
        </div>
    );
}

export function Panel({
    children,
    className,
    title,
    description,
    actions,
}: {
    children: ReactNode;
    className?: string;
    title?: ReactNode;
    description?: ReactNode;
    actions?: ReactNode;
}) {
    return (
        <section className={cn('bg-card rounded-xl border shadow-[0_1px_2px_rgba(16,24,40,0.04)]', className)}>
            {(title || actions) && (
                <div className="flex items-start justify-between gap-3 border-b px-4 py-3 md:px-5">
                    <div>
                        {title && <h2 className="text-sm font-semibold">{title}</h2>}
                        {description && <p className="text-muted-foreground mt-0.5 text-xs">{description}</p>}
                    </div>
                    {actions}
                </div>
            )}
            {children}
        </section>
    );
}

export function EmptyState({
    title,
    description,
    action,
    icon: Icon = Inbox,
}: {
    title: string;
    description?: ReactNode;
    action?: ReactNode;
    icon?: React.ElementType;
}) {
    return (
        <div className="flex flex-col items-center justify-center px-6 py-14 text-center">
            <div className="bg-muted text-muted-foreground mb-3 flex size-12 items-center justify-center rounded-full">
                <Icon className="size-6" />
            </div>
            <p className="font-medium">{title}</p>
            {description && <p className="text-muted-foreground mt-1 max-w-sm text-sm">{description}</p>}
            {action && <div className="mt-4">{action}</div>}
        </div>
    );
}

export function Pagination<T>({ data }: { data: Paginated<T> }) {
    if (data.last_page <= 1) {
        return data.total > 0 ? <div className="text-muted-foreground border-t px-4 py-3 text-xs">{data.total} data</div> : null;
    }
    const prev = data.links[0];
    const next = data.links[data.links.length - 1];
    const pages = data.links.slice(1, -1);
    return (
        <div className="flex flex-col items-center justify-between gap-2 border-t px-4 py-3 sm:flex-row">
            <p className="text-muted-foreground text-xs">
                Menampilkan {data.from}–{data.to} dari {data.total} data
            </p>
            <div className="flex items-center gap-1">
                <PageLink link={prev} label={<ChevronLeft className="size-4" />} />
                {pages.map((l, i) => (
                    <PageLink key={i} link={l} label={l.label} />
                ))}
                <PageLink link={next} label={<ChevronRight className="size-4" />} />
            </div>
        </div>
    );
}

function PageLink({ link, label }: { link: { url: string | null; active: boolean }; label: ReactNode }) {
    const cls = cn(
        'inline-flex h-8 min-w-8 items-center justify-center rounded-md px-2 text-xs',
        link.active ? 'bg-primary text-primary-foreground' : 'hover:bg-muted',
        !link.url && 'pointer-events-none opacity-40',
    );
    if (!link.url) return <span className={cls}>{label}</span>;
    return (
        <Link href={link.url} preserveScroll preserveState className={cls}>
            {label}
        </Link>
    );
}

/** Filter/pencarian yang disinkronkan ke query string (debounce). */
export function useFilters<T extends Record<string, string>>(initial: T, url?: string) {
    const [filters, setFilters] = useState<T>(initial);
    const first = useRef(true);
    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const t = setTimeout(() => {
            const query = Object.fromEntries(Object.entries(filters).filter(([, v]) => v !== '' && v !== null));
            router.get(url ?? window.location.pathname, query, { preserveState: true, preserveScroll: true, replace: true });
        }, 300);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [JSON.stringify(filters)]);
    return [filters, (patch: Partial<T>) => setFilters((f) => ({ ...f, ...patch }))] as const;
}

export function SearchInput({
    value,
    onChange,
    placeholder = 'Cari…',
    className,
}: {
    value: string;
    onChange: (v: string) => void;
    placeholder?: string;
    className?: string;
}) {
    return (
        <div className={cn('relative w-full sm:w-72', className)}>
            <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
            <Input value={value} onChange={(e) => onChange(e.target.value)} placeholder={placeholder} className="h-9 pr-8 pl-9" />
            {value && (
                <button
                    type="button"
                    onClick={() => onChange('')}
                    className="text-muted-foreground hover:text-foreground absolute top-1/2 right-2 -translate-y-1/2"
                    aria-label="Hapus pencarian"
                >
                    <X className="size-4" />
                </button>
            )}
        </div>
    );
}

export const NONE = '__none__';

export function SelectInput({
    value,
    onChange,
    options,
    placeholder = 'Pilih…',
    allowEmpty,
    emptyLabel = '— Tidak ada —',
    className,
    id,
    disabled,
}: {
    value: string;
    onChange: (v: string) => void;
    options: Option[];
    placeholder?: string;
    allowEmpty?: boolean;
    emptyLabel?: string;
    className?: string;
    id?: string;
    disabled?: boolean;
}) {
    return (
        <Select
            value={value === '' ? (allowEmpty ? NONE : undefined) : value}
            onValueChange={(v) => onChange(v === NONE ? '' : v)}
            disabled={disabled}
        >
            <SelectTrigger id={id} className={cn('h-9', className)}>
                <SelectValue placeholder={placeholder} />
            </SelectTrigger>
            <SelectContent>
                {allowEmpty && <SelectItem value={NONE}>{emptyLabel}</SelectItem>}
                {options.map((o) => (
                    <SelectItem key={o.value} value={o.value}>
                        {o.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

export function Field({
    label,
    htmlFor,
    error,
    help,
    required,
    tip,
    children,
    className,
}: {
    label: string;
    htmlFor?: string;
    error?: string;
    help?: ReactNode;
    required?: boolean;
    tip?: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('grid gap-1.5', className)}>
            <div className="flex items-center gap-1">
                <Label htmlFor={htmlFor} className="text-[13px]">
                    {label}
                    {required && <span className="text-destructive ml-0.5">*</span>}
                </Label>
                {tip && <InfoTip text={tip} />}
            </div>
            {children}
            {error ? <p className="text-destructive text-xs">{error}</p> : help ? <p className="text-muted-foreground text-xs">{help}</p> : null}
        </div>
    );
}

export function InfoTip({ text }: { text: string }) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <button type="button" className="text-muted-foreground hover:text-foreground" aria-label="Info">
                    <HelpCircle className="size-3.5" />
                </button>
            </TooltipTrigger>
            <TooltipContent className="max-w-64 text-xs leading-relaxed">{text}</TooltipContent>
        </Tooltip>
    );
}

export function SwitchField({
    label,
    checked,
    onChange,
    help,
    disabled,
}: {
    label: string;
    checked: boolean;
    onChange: (v: boolean) => void;
    help?: string;
    disabled?: boolean;
}) {
    return (
        <label
            className={cn('flex cursor-pointer items-start justify-between gap-4 rounded-lg border p-3', disabled && 'cursor-not-allowed opacity-60')}
        >
            <span>
                <span className="block text-sm font-medium">{label}</span>
                {help && <span className="text-muted-foreground mt-0.5 block text-xs">{help}</span>}
            </span>
            <Switch checked={checked} onCheckedChange={onChange} disabled={disabled} />
        </label>
    );
}

export function ConfirmDialog({
    open,
    onOpenChange,
    title,
    description,
    confirmLabel = 'Ya, lanjutkan',
    destructive,
    processing,
    onConfirm,
    children,
}: {
    open: boolean;
    onOpenChange: (v: boolean) => void;
    title: string;
    description?: ReactNode;
    confirmLabel?: string;
    destructive?: boolean;
    processing?: boolean;
    onConfirm: () => void;
    children?: ReactNode;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    {description && <DialogDescription>{description}</DialogDescription>}
                </DialogHeader>
                {children}
                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                        Batal
                    </Button>
                    <Button variant={destructive ? 'destructive' : 'default'} onClick={onConfirm} disabled={processing}>
                        {processing && <LoaderCircle className="animate-spin" />}
                        {confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function StatusBadge({ active, labels = ['Aktif', 'Nonaktif'] }: { active: boolean; labels?: [string, string] }) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium',
                active ? 'bg-success/10 text-success' : 'bg-muted text-muted-foreground',
            )}
        >
            <span className={cn('size-1.5 rounded-full', active ? 'bg-success' : 'bg-muted-foreground/50')} />
            {active ? labels[0] : labels[1]}
        </span>
    );
}

/** Input angka dengan pemisah ribuan Indonesia; nilai yang dikirim tetap angka murni (string). */
export function MoneyInput({
    value,
    onChange,
    id,
    placeholder = '0',
    prefix = 'Rp',
    className,
    disabled,
}: {
    value: string | number;
    onChange: (v: string) => void;
    id?: string;
    placeholder?: string;
    prefix?: string;
    className?: string;
    disabled?: boolean;
}) {
    const display = value === '' || value === null || value === undefined ? '' : Number(value).toLocaleString('id-ID', { maximumFractionDigits: 4 });
    return (
        <div className={cn('relative', className)}>
            {prefix && <span className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-sm">{prefix}</span>}
            <Input
                id={id}
                inputMode="decimal"
                disabled={disabled}
                className={cn('tabular h-9 text-right', prefix && 'pl-10')}
                placeholder={placeholder}
                value={display}
                onChange={(e) => {
                    const raw = e.target.value
                        .replace(/\./g, '')
                        .replace(',', '.')
                        .replace(/[^\d.]/g, '');
                    onChange(raw);
                }}
            />
        </div>
    );
}
