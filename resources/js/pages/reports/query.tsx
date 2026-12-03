import { ConfirmDialog, Field, PageHeader, Panel, SelectInput } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import { date, dateTime, number, rupiah } from '@/lib/format';
import { postJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { type Option } from '@/types';
import { Head, router } from '@inertiajs/react';
import { DatabaseZap, Download, FolderOpen, LoaderCircle, Play, Plus, Save, Trash2, X } from 'lucide-react';
import { useMemo, useState } from 'react';

type ColType = 'text' | 'money' | 'qty' | 'int' | 'date' | 'datetime';
interface Column {
    key: string;
    label: string;
    type: ColType;
}
interface Dataset {
    key: string;
    label: string;
    columns: Column[];
}
interface Filter {
    column: string;
    op: string;
    value: string;
}
interface Aggregate {
    column: string;
    fn: string;
}
interface Definition {
    dataset: string;
    columns: string[];
    filters: Filter[];
    group: string[];
    aggregates: Aggregate[];
    sort: string;
    dir: 'asc' | 'desc';
    limit: number;
}
interface Saved {
    id: number;
    name: string;
    dataset: string;
    definition: Definition;
    user: string | null;
}
interface Result {
    columns: Column[];
    rows: Record<string, string | number | null>[];
    totals: Record<string, string>;
    notes: string[];
    truncated: boolean;
}
interface Props {
    catalog: Dataset[];
    ops: Option[];
    aggregates: Option[];
    saved: Saved[];
    can: { export: boolean };
}

const NO_VALUE = ['empty', 'not_empty'];
const blank = (ds: Dataset | undefined): Definition => ({
    dataset: ds?.key ?? '',
    columns: ds?.columns.slice(0, 6).map((c) => c.key) ?? [],
    filters: [],
    group: [],
    aggregates: [],
    sort: '',
    dir: 'asc',
    limit: 1000,
});

function cell(type: ColType, v: string | number | null | undefined) {
    if (v === null || v === undefined || v === '') return <span className="text-muted-foreground">–</span>;
    if (type === 'money') return rupiah(v);
    if (type === 'qty' || type === 'int') return number(v);
    if (type === 'date') return date(String(v), 'short');
    if (type === 'datetime') return dateTime(String(v));
    return String(v);
}

/** Query Data — pengganti "Query Lain-lain" Beecloud tanpa SQL mentah: pilih data, kolom, filter, kelompok. */
export default function QueryPage({ catalog, ops, aggregates, saved, can }: Props) {
    const [def, setDef] = useState<Definition>(() => blank(catalog[0]));
    const [mode, setMode] = useState<'rows' | 'group'>('rows');
    const [result, setResult] = useState<Result | null>(null);
    const [running, setRunning] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState<Saved | null>(null);
    const [title, setTitle] = useState('');
    const [saveName, setSaveName] = useState('');
    const [saveError, setSaveError] = useState<string | undefined>();
    const [saveBusy, setSaveBusy] = useState(false);

    const ds = catalog.find((d) => d.key === def.dataset);
    const colOptions = useMemo(() => (ds?.columns ?? []).map((c) => ({ value: c.key, label: c.label })), [ds]);
    const numeric = useMemo(() => (ds?.columns ?? []).filter((c) => ['money', 'qty', 'int'].includes(c.type)), [ds]);
    const patch = (p: Partial<Definition>) => setDef((d) => ({ ...d, ...p }));
    // definisi yang dikirim: mode baris → kolom; mode kelompok → group & ringkasan
    const payload = (): Definition =>
        mode === 'rows'
            ? { ...def, group: [], aggregates: [] }
            : { ...def, columns: [], aggregates: def.aggregates.length ? def.aggregates : [{ column: '', fn: 'count' }] };

    const run = async () => {
        setRunning(true);
        setError(null);
        try {
            setResult(await postJson<Result>('/query/run', payload()));
        } catch (e) {
            setResult(null);
            setError((e as Error).message);
        } finally {
            setRunning(false);
        }
    };
    const load = (s: Saved) => {
        const d = { ...blank(catalog.find((c) => c.key === s.dataset)), ...s.definition };
        setDef(d);
        setMode(d.group?.length || d.aggregates?.length ? 'group' : 'rows');
        setTitle(s.name);
        setResult(null);
    };
    const exportUrl = (format: string) =>
        `/query/export/${format}?q=${encodeURIComponent(JSON.stringify(payload()))}&title=${encodeURIComponent(title || 'Query data')}`;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Laporan', href: '/reports' },
                { title: 'Query data', href: '/query' },
            ]}
        >
            <Head title="Query data" />
            <PageHeader
                icon={DatabaseZap}
                title="Query data"
                description="Tarik data apa saja tanpa menulis SQL: pilih data, kolom, filter, lalu jalankan. Bisa dikelompokkan & dijumlahkan, disimpan, dan diekspor."
                actions={
                    <>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="outline">
                                    <FolderOpen /> Query tersimpan
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-72">
                                {saved.length === 0 && <div className="text-muted-foreground px-2 py-1.5 text-sm">Belum ada query tersimpan.</div>}
                                {saved.map((s) => (
                                    <DropdownMenuItem key={s.id} onSelect={() => load(s)} className="flex items-center justify-between gap-2">
                                        <span className="truncate">
                                            {s.name}
                                            <span className="text-muted-foreground block text-xs">
                                                {catalog.find((c) => c.key === s.dataset)?.label ?? s.dataset}
                                                {s.user && ` · ${s.user}`}
                                            </span>
                                        </span>
                                        <button
                                            type="button"
                                            className="text-muted-foreground hover:text-destructive"
                                            aria-label={`Hapus ${s.name}`}
                                            onClick={(e) => {
                                                e.stopPropagation();
                                                e.preventDefault();
                                                setDeleting(s);
                                            }}
                                        >
                                            <Trash2 className="size-4" />
                                        </button>
                                    </DropdownMenuItem>
                                ))}
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onSelect={() => (setDef(blank(catalog[0])), setMode('rows'), setTitle(''), setResult(null))}>
                                    <Plus /> Query baru
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <Button
                            variant="outline"
                            onClick={() => {
                                setSaveName(title);
                                setSaveError(undefined);
                                setSaving(true);
                            }}
                        >
                            <Save /> Simpan query
                        </Button>
                    </>
                }
            />

            <Panel className="grid gap-4 p-4 md:p-5">
                <div className="grid gap-4 md:grid-cols-3">
                    <Field label="Data">
                        <SelectInput
                            value={def.dataset}
                            onChange={(v) => (setDef(blank(catalog.find((c) => c.key === v))), setResult(null))}
                            options={catalog.map((d) => ({ value: d.key, label: d.label }))}
                        />
                    </Field>
                    <Field label="Bentuk hasil" className="md:col-span-2">
                        <Tabs value={mode} onValueChange={(v) => setMode(v as 'rows' | 'group')}>
                            <TabsList>
                                <TabsTrigger value="rows">Daftar baris</TabsTrigger>
                                <TabsTrigger value="group">Kelompokkan & ringkas</TabsTrigger>
                            </TabsList>
                        </Tabs>
                    </Field>
                </div>

                {mode === 'rows' ? (
                    <Field label="Kolom yang ditampilkan">
                        <div className="flex flex-wrap gap-x-4 gap-y-2 rounded-lg border p-3">
                            {ds?.columns.map((c) => (
                                <label key={c.key} className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        checked={def.columns.includes(c.key)}
                                        onCheckedChange={(v) =>
                                            patch({ columns: v ? [...def.columns, c.key] : def.columns.filter((k) => k !== c.key) })
                                        }
                                    />
                                    {c.label}
                                </label>
                            ))}
                        </div>
                    </Field>
                ) : (
                    <div className="grid gap-4 md:grid-cols-2">
                        <Field label="Kelompokkan menurut" help="Contoh: Bulan, lalu Kategori.">
                            <div className="grid gap-2">
                                {def.group.map((g, i) => (
                                    <div key={i} className="flex gap-2">
                                        <SelectInput
                                            value={g}
                                            onChange={(v) => patch({ group: def.group.map((x, j) => (j === i ? v : x)) })}
                                            options={colOptions}
                                        />
                                        <Button variant="ghost" size="icon" onClick={() => patch({ group: def.group.filter((_, j) => j !== i) })}>
                                            <X />
                                        </Button>
                                    </div>
                                ))}
                                {def.group.length < 5 && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="justify-self-start"
                                        onClick={() => patch({ group: [...def.group, colOptions[0]?.value ?? ''] })}
                                    >
                                        <Plus /> Tambah kelompok
                                    </Button>
                                )}
                            </div>
                        </Field>
                        <Field label="Ringkasan" help="Tanpa ringkasan = jumlah baris per kelompok.">
                            <div className="grid gap-2">
                                {def.aggregates.map((a, i) => (
                                    <div key={i} className="flex gap-2">
                                        <SelectInput
                                            className="w-36"
                                            value={a.fn}
                                            onChange={(fn) => patch({ aggregates: def.aggregates.map((x, j) => (j === i ? { ...x, fn } : x)) })}
                                            options={aggregates}
                                        />
                                        <SelectInput
                                            value={a.column}
                                            onChange={(column) =>
                                                patch({ aggregates: def.aggregates.map((x, j) => (j === i ? { ...x, column } : x)) })
                                            }
                                            options={
                                                a.fn === 'count'
                                                    ? [{ value: '', label: 'Semua baris' }, ...colOptions]
                                                    : numeric.map((c) => ({ value: c.key, label: c.label }))
                                            }
                                        />
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            onClick={() => patch({ aggregates: def.aggregates.filter((_, j) => j !== i) })}
                                        >
                                            <X />
                                        </Button>
                                    </div>
                                ))}
                                {def.aggregates.length < 10 && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        className="justify-self-start"
                                        onClick={() => patch({ aggregates: [...def.aggregates, { fn: 'sum', column: numeric[0]?.key ?? '' }] })}
                                    >
                                        <Plus /> Tambah ringkasan
                                    </Button>
                                )}
                            </div>
                        </Field>
                    </div>
                )}

                <Field label="Filter">
                    <div className="grid gap-2">
                        {def.filters.map((f, i) => (
                            <div key={i} className="grid gap-2 sm:grid-cols-[1fr_11rem_1fr_auto]">
                                <SelectInput
                                    value={f.column}
                                    onChange={(column) => patch({ filters: def.filters.map((x, j) => (j === i ? { ...x, column } : x)) })}
                                    options={colOptions}
                                />
                                <SelectInput
                                    value={f.op}
                                    onChange={(op) => patch({ filters: def.filters.map((x, j) => (j === i ? { ...x, op } : x)) })}
                                    options={ops}
                                />
                                {NO_VALUE.includes(f.op) ? (
                                    <div />
                                ) : (
                                    <Input
                                        className="h-9"
                                        type={
                                            ['date', 'datetime'].includes(ds?.columns.find((c) => c.key === f.column)?.type ?? '') ? 'date' : 'text'
                                        }
                                        value={f.value}
                                        onChange={(e) =>
                                            patch({ filters: def.filters.map((x, j) => (j === i ? { ...x, value: e.target.value } : x)) })
                                        }
                                    />
                                )}
                                <Button variant="ghost" size="icon" onClick={() => patch({ filters: def.filters.filter((_, j) => j !== i) })}>
                                    <X />
                                </Button>
                            </div>
                        ))}
                        {def.filters.length < 20 && (
                            <Button
                                variant="outline"
                                size="sm"
                                className="justify-self-start"
                                onClick={() => patch({ filters: [...def.filters, { column: colOptions[0]?.value ?? '', op: '=', value: '' }] })}
                            >
                                <Plus /> Tambah filter
                            </Button>
                        )}
                    </div>
                </Field>

                <div className="flex flex-wrap items-end gap-3">
                    <Field label="Urutkan" className="min-w-48">
                        <SelectInput
                            value={def.sort}
                            onChange={(sort) => patch({ sort })}
                            options={
                                mode === 'rows'
                                    ? colOptions.filter((o) => def.columns.includes(o.value))
                                    : [
                                          ...colOptions.filter((o) => def.group.includes(o.value)),
                                          ...def.aggregates.map((a) => ({
                                              value: a.fn === 'count' && !a.column ? 'count_all' : `${a.fn}_${a.column}`,
                                              label: `${aggregates.find((x) => x.value === a.fn)?.label} ${colOptions.find((o) => o.value === a.column)?.label ?? 'baris'}`,
                                          })),
                                      ]
                            }
                            allowEmpty
                            emptyLabel="Tanpa urutan"
                        />
                    </Field>
                    <Field label="Arah" className="w-36">
                        <SelectInput
                            value={def.dir}
                            onChange={(v) => patch({ dir: v as 'asc' | 'desc' })}
                            options={[
                                { value: 'asc', label: 'Naik (A→Z, kecil→besar)' },
                                { value: 'desc', label: 'Turun (Z→A, besar→kecil)' },
                            ]}
                        />
                    </Field>
                    <Field label="Maks. baris" className="w-28">
                        <Input
                            type="number"
                            min={1}
                            max={5000}
                            className="h-9"
                            value={def.limit}
                            onChange={(e) => patch({ limit: Math.max(1, Math.min(5000, Number(e.target.value) || 1)) })}
                        />
                    </Field>
                    <Button onClick={run} disabled={running || !def.dataset}>
                        {running ? <LoaderCircle className="animate-spin" /> : <Play />} Jalankan
                    </Button>
                    {can.export && result && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="outline">
                                    <Download /> Ekspor
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent>
                                <DropdownMenuItem asChild>
                                    <a href={exportUrl('xlsx')}>Excel (.xlsx)</a>
                                </DropdownMenuItem>
                                <DropdownMenuItem asChild>
                                    <a href={exportUrl('csv')}>CSV</a>
                                </DropdownMenuItem>
                                <DropdownMenuItem asChild>
                                    <a href={exportUrl('print')} target="_blank" rel="noreferrer">
                                        Cetak
                                    </a>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
                {error && <p className="text-destructive text-sm">{error}</p>}
            </Panel>

            {result && (
                <Panel>
                    <div className="text-muted-foreground border-b px-4 py-3 text-sm">
                        {result.rows.length} baris{result.notes.map((n) => ` · ${n}`)}
                    </div>
                    {result.rows.length === 0 ? (
                        <p className="text-muted-foreground px-4 py-8 text-center text-sm">Data tidak ditemukan.</p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    {result.columns.map((c) => (
                                        <TableHead key={c.key} className={cn(['money', 'qty', 'int'].includes(c.type) && 'text-right')}>
                                            {c.label}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {result.rows.map((r, i) => (
                                    <TableRow key={i}>
                                        {result.columns.map((c) => (
                                            <TableCell key={c.key} className={cn(['money', 'qty', 'int'].includes(c.type) && 'tabular text-right')}>
                                                {cell(c.type, r[c.key])}
                                            </TableCell>
                                        ))}
                                    </TableRow>
                                ))}
                            </TableBody>
                            {Object.keys(result.totals).length > 0 && (
                                <TableBody className="bg-muted/40 border-t">
                                    <TableRow>
                                        {result.columns.map((c, i) => (
                                            <TableCell
                                                key={c.key}
                                                className={cn('font-semibold', ['money', 'qty', 'int'].includes(c.type) && 'tabular text-right')}
                                            >
                                                {result.totals[c.key] !== undefined
                                                    ? i === 0 && result.totals[c.key] === 'Total'
                                                        ? 'Total'
                                                        : cell(c.type, result.totals[c.key])
                                                    : ''}
                                            </TableCell>
                                        ))}
                                    </TableRow>
                                </TableBody>
                            )}
                        </Table>
                    )}
                </Panel>
            )}

            <ConfirmDialog
                open={saving}
                onOpenChange={setSaving}
                title="Simpan query"
                description="Query bisa dimuat lagi oleh pengguna lain yang punya akses Query data. Nama yang sama akan ditimpa."
                confirmLabel="Simpan"
                processing={saveBusy}
                onConfirm={() =>
                    router.post(
                        '/query/saved',
                        { name: saveName, definition: payload() as unknown as Record<string, string> },
                        {
                            preserveScroll: true,
                            onStart: () => setSaveBusy(true),
                            onFinish: () => setSaveBusy(false),
                            onError: (e) => setSaveError(e.name ?? Object.values(e)[0]),
                            onSuccess: () => (setSaving(false), setTitle(saveName)),
                        },
                    )
                }
            >
                <Field label="Nama query" required error={saveError}>
                    <Input value={saveName} onChange={(e) => setSaveName(e.target.value)} placeholder="Omzet per bulan per kategori" />
                </Field>
            </ConfirmDialog>
            <ConfirmDialog
                open={!!deleting}
                onOpenChange={(v) => !v && setDeleting(null)}
                title={`Hapus query "${deleting?.name ?? ''}"?`}
                destructive
                confirmLabel="Hapus"
                onConfirm={() =>
                    deleting && router.delete(`/query/saved/${deleting.id}`, { preserveScroll: true, onSuccess: () => setDeleting(null) })
                }
            />
        </AppLayout>
    );
}
