import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { getJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { ScanBarcode } from 'lucide-react';
import { useEffect, useState } from 'react';

export const parseSerials = (text: string) => [
    ...new Map(
        text
            .split(/[\r\n,;]+/)
            .map((s) => s.trim().toUpperCase())
            .filter(Boolean)
            .map((s) => [s, s]),
    ).values(),
];

/**
 * Isian nomor seri per baris barang. Masuk: ketik/scan nomor baru. Keluar: pilih dari unit yang ada di gudang.
 * Kosong = sistem memilih otomatis (keluar: FIFO; masuk: nomor dibuat otomatis).
 */
export function SerialField({
    value,
    onChange,
    expected,
    productId,
    warehouseId,
    direction,
    productName,
}: {
    value: string[];
    onChange: (v: string[]) => void;
    expected: number;
    productId: number;
    warehouseId?: string | number;
    direction: 'in' | 'out';
    productName: string;
}) {
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const [available, setAvailable] = useState<string[] | null>(null);
    useEffect(() => {
        if (!open) return;
        setText(value.join('\n'));
        if (direction === 'out' && warehouseId) {
            setAvailable(null);
            getJson<string[]>(`/inventory/serials/available?product_id=${productId}&warehouse_id=${warehouseId}`).then(setAvailable);
        }
    }, [open, direction, productId, warehouseId, value]);
    const list = parseSerials(text);
    const ok = value.length === 0 || value.length === expected;

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                className={cn(
                    'mt-1 inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-xs',
                    ok ? 'text-muted-foreground hover:bg-muted' : 'border-destructive text-destructive',
                )}
            >
                <ScanBarcode className="size-3" />
                No. seri {value.length ? `${value.length}/${expected}` : direction === 'out' ? '(otomatis FIFO)' : '(otomatis)'}
            </button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Nomor seri — {productName}</DialogTitle>
                        <DialogDescription>
                            Scan atau ketik satu nomor per baris. Dibutuhkan {expected} nomor.
                            {direction === 'out'
                                ? ' Kosongkan agar sistem memilih unit terlama di gudang.'
                                : ' Kosongkan agar sistem membuat nomor otomatis.'}
                        </DialogDescription>
                    </DialogHeader>
                    <Textarea
                        autoFocus
                        rows={8}
                        className="font-mono"
                        value={text}
                        onChange={(e) => setText(e.target.value)}
                        placeholder="IMEI / nomor mesin / SN"
                    />
                    <p className={cn('text-xs', list.length && list.length !== expected ? 'text-destructive' : 'text-muted-foreground')}>
                        {list.length} dari {expected} nomor
                    </p>
                    {direction === 'out' && (
                        <div className="max-h-40 overflow-y-auto">
                            <div className="text-muted-foreground mb-1 text-xs">Tersedia di gudang ini:</div>
                            {available === null ? (
                                <p className="text-muted-foreground text-xs">{warehouseId ? 'Memuat…' : 'Pilih gudang dulu.'}</p>
                            ) : available.length === 0 ? (
                                <p className="text-muted-foreground text-xs">Belum ada nomor seri terdaftar di gudang ini.</p>
                            ) : (
                                <div className="flex flex-wrap gap-1">
                                    {available
                                        .filter((s) => !list.includes(s))
                                        .map((s) => (
                                            <button
                                                key={s}
                                                type="button"
                                                className="hover:bg-accent rounded border px-1.5 py-0.5 font-mono text-xs"
                                                onClick={() => setText((t) => (t.trim() ? `${t.trim()}\n${s}` : s))}
                                            >
                                                {s}
                                            </button>
                                        ))}
                                </div>
                            )}
                        </div>
                    )}
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => (onChange([]), setOpen(false))}>
                            Kosongkan
                        </Button>
                        <Button onClick={() => (onChange(list), setOpen(false))}>Simpan</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
