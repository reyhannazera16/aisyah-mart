import { Field, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { ProductPicker } from '@/components/app/product-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { rupiah } from '@/lib/format';
import { Head, Link } from '@inertiajs/react';
import { Printer, Tags, Trash2 } from 'lucide-react';
import { useState } from 'react';

type Row = { id: number; name: string; sku: string; price: string; code: string; codes: string[]; copies: number };
type Paper = { key: string; label: string; w: number; h: number; cols: number; gap: number; margin: number; type: 'barcode' | 'shelf' };
interface ServerPaper {
    id: number;
    code: string;
    name: string;
    type: 'barcode' | 'shelf';
    label_width: string;
    label_height: string;
    columns: number;
    gap: string;
    margin: string;
}

// ukuran bawaan; ukuran lain ditambah di Master › Ukuran Kertas Label
const builtIn: Paper[] = [
    { key: '33x15', label: 'Label 33×15 mm (3 kolom)', w: 33, h: 15, cols: 3, gap: 1, margin: 1, type: 'barcode' },
    { key: '38x25', label: 'Label 38×25 mm (2 kolom)', w: 38, h: 25, cols: 2, gap: 1, margin: 1, type: 'barcode' },
    { key: '50x30', label: 'Label 50×30 mm', w: 50, h: 30, cols: 1, gap: 1, margin: 1, type: 'barcode' },
    { key: 'a4', label: 'Kertas A4 (3×7 label)', w: 63, h: 38, cols: 3, gap: 2, margin: 8, type: 'barcode' },
    { key: 'a4-shelf', label: 'Label rak harga – A4 3 kolom', w: 63, h: 34, cols: 3, gap: 2, margin: 8, type: 'shelf' },
];

export default function Labels({ papers: server = [], can }: { papers?: ServerPaper[]; can?: { manage_papers: boolean } }) {
    const papers: Paper[] = [
        ...server.map((p) => ({
            key: `db-${p.id}`,
            label: `${p.code} · ${p.name}${p.type === 'shelf' ? ' (label rak)' : ''}`,
            w: Number(p.label_width),
            h: Number(p.label_height),
            cols: Number(p.columns) || 1,
            gap: Number(p.gap),
            margin: Number(p.margin),
            type: p.type,
        })),
        ...builtIn,
    ];
    const [rows, setRows] = useState<Row[]>([]);
    const [paperKey, setPaperKey] = useState(papers.find((p) => p.key === '38x25')?.key ?? papers[0].key);
    const [showPrice, setShowPrice] = useState(true);
    const paper = papers.find((p) => p.key === paperKey) ?? papers[0];

    const print = () => {
        const p = paper;
        const small = p.h < 20;
        const shelf = p.type === 'shelf';
        const w = window.open('', '_blank');
        if (!w) return;
        w.document.write(`<!doctype html><html><head><title>Label ${shelf ? 'rak' : 'barcode'}</title><style>
            @page{margin:${p.margin}mm} body{margin:0;font-family:system-ui,sans-serif}
            .g{display:grid;grid-template-columns:repeat(${p.cols},${p.w}mm);gap:${p.gap}mm}
            .l{width:${p.w}mm;height:${p.h}mm;overflow:hidden;text-align:center;padding:1mm;box-sizing:border-box;page-break-inside:avoid${shelf ? ';border:0.2mm solid #999;text-align:left;padding:1.5mm 2mm;display:flex;flex-direction:column' : ''}}
            .n{font-size:${shelf ? 9 : small ? 6 : 8}px;font-weight:600;${shelf ? 'line-height:1.2;max-height:2.4em;overflow:hidden' : 'white-space:nowrap;overflow:hidden;text-overflow:ellipsis'}}
            img{width:100%;height:${shelf ? Math.max(6, p.h * 0.22) : small ? 6 : 10}mm} .c{font-size:6px;font-family:monospace}
            .p{font-size:${shelf ? Math.max(12, Math.round(p.h * 0.55)) : small ? 7 : 10}px;font-weight:800${shelf ? ';margin:auto 0 0' : ''}}
        </style></head><body><div class="g"></div></body></html>`);
        w.document.close();
        const grid = w.document.querySelector('.g')!;
        rows.forEach((r) => {
            for (let i = 0; i < r.copies; i++) {
                const el = w.document.createElement('div');
                el.className = 'l';
                const n = w.document.createElement('div');
                n.className = 'n';
                n.textContent = r.name;
                const img = w.document.createElement('img');
                img.src = `/products/${r.id}/barcode?code=${encodeURIComponent(r.code)}`;
                const c = w.document.createElement('div');
                c.className = 'c';
                c.textContent = r.code;
                const pr = w.document.createElement('div');
                pr.className = 'p';
                pr.textContent = rupiah(r.price);
                // label rak: nama → harga besar → barcode kecil; label barcode: nama → barcode → kode → harga
                if (shelf) el.append(n, pr, img, c);
                else {
                    el.append(n, img, c);
                    if (showPrice) el.append(pr);
                }
                grid.append(el);
            }
        });
        const imgs = Array.from(w.document.images);
        Promise.all(
            imgs.map((im) =>
                im.complete
                    ? Promise.resolve()
                    : new Promise((res) => {
                          im.onload = res;
                          im.onerror = res;
                      }),
            ),
        ).then(() => w.print());
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Produk', href: '/products' },
                { title: 'Cetak label barcode', href: '#' },
            ]}
        >
            <Head title="Cetak label barcode" />
            <PageHeader
                icon={Tags}
                title="Cetak label barcode"
                description="Pilih produk dan jumlah label, lalu cetak ke printer label atau kertas A4."
                actions={
                    <Button disabled={!rows.length} onClick={print}>
                        <Printer /> Cetak {rows.reduce((s, r) => s + r.copies, 0)} label
                    </Button>
                }
            />
            <Panel className="grid gap-4 p-4 sm:grid-cols-3 md:p-5">
                <Field
                    label="Ukuran kertas"
                    className="sm:col-span-2"
                    help={
                        can?.manage_papers ? (
                            <Link href="/master/label-papers" className="text-primary hover:underline">
                                Atur ukuran kertas label…
                            </Link>
                        ) : undefined
                    }
                >
                    <SelectInput value={paperKey} onChange={setPaperKey} options={papers.map((p) => ({ value: p.key, label: p.label }))} />
                </Field>
                {paper.type === 'shelf' ? (
                    <p className="text-muted-foreground self-end pb-2 text-sm">Label rak: nama, harga besar, dan barcode kecil.</p>
                ) : (
                    <label className="flex items-center gap-2 self-end pb-2 text-sm">
                        <input type="checkbox" checked={showPrice} onChange={(e) => setShowPrice(e.target.checked)} /> Tampilkan harga
                    </label>
                )}
            </Panel>
            <Panel
                title="Produk"
                actions={
                    <ProductPicker
                        label="Tambah / scan produk"
                        exclude={rows.map((r) => String(r.id))}
                        onPick={(p) => {
                            const codes = [...new Set([...(p.units.map((u) => u.barcode).filter(Boolean) as string[]), p.sku])];
                            setRows([...rows, { id: p.id, name: p.name, sku: p.sku, price: p.selling_price, code: codes[0], codes, copies: 1 }]);
                        }}
                    />
                }
            >
                {rows.length === 0 ? (
                    <p className="text-muted-foreground px-5 py-8 text-center text-sm">Belum ada produk dipilih.</p>
                ) : (
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground text-xs uppercase">
                            <tr>
                                <th className="px-4 py-2 text-left">Produk</th>
                                <th className="px-4 py-2 text-left">Kode di label</th>
                                <th className="w-28 px-4 py-2 text-right">Jumlah</th>
                                <th className="w-10" />
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {rows.map((r, i) => (
                                <tr key={r.id}>
                                    <td className="px-4 py-2">
                                        <div className="font-medium">{r.name}</div>
                                        <div className="text-muted-foreground text-xs">{rupiah(r.price)}</div>
                                    </td>
                                    <td className="px-4 py-2">
                                        <SelectInput
                                            value={r.code}
                                            onChange={(v) => setRows(rows.map((x, j) => (j === i ? { ...x, code: v } : x)))}
                                            options={r.codes.map((c) => ({ value: c, label: c }))}
                                        />
                                    </td>
                                    <td className="px-4 py-2">
                                        <Input
                                            type="number"
                                            min={1}
                                            max={500}
                                            className="h-9 text-right"
                                            value={r.copies}
                                            onChange={(e) =>
                                                setRows(
                                                    rows.map((x, j) =>
                                                        j === i ? { ...x, copies: Math.max(1, Math.min(500, Number(e.target.value))) } : x,
                                                    ),
                                                )
                                            }
                                        />
                                    </td>
                                    <td className="px-2">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="text-destructive size-8"
                                            onClick={() => setRows(rows.filter((_, j) => j !== i))}
                                        >
                                            <Trash2 />
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </Panel>
        </AppLayout>
    );
}
