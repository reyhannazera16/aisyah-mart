import { useIdempotency } from '@/components/app/inventory';
import { Field, MoneyInput, SelectInput } from '@/components/app/page';
import { ProofPicker, type ProofRow } from '@/components/app/proof';
import { TaggingFields, type TaggingOptions } from '@/components/app/tagging';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Textarea } from '@/components/ui/textarea';
import { type Option } from '@/types';
import { useForm } from '@inertiajs/react';
import { LoaderCircle, Paperclip } from 'lucide-react';
import { useCallback, useEffect } from 'react';

export type VoucherOptions = {
    cash_accounts: Option[];
    categories: Option[];
    income_accounts: Option[];
    suppliers: Option[];
    tagging?: TaggingOptions;
};

const copy: Record<string, { title: string; desc: string; amount: string; from: string }> = {
    expense: {
        title: 'Catat biaya',
        desc: 'Pengeluaran operasional seperti gaji, listrik, sewa. Mengurangi kas dan tercatat sebagai beban di laba rugi.',
        amount: 'Jumlah biaya',
        from: 'Dibayar dari',
    },
    income: {
        title: 'Catat pendapatan lain',
        desc: 'Uang masuk selain penjualan (sewa titip, bunga bank, dll.).',
        amount: 'Jumlah diterima',
        from: 'Masuk ke',
    },
    transfer: {
        title: 'Transfer antar kas',
        desc: 'Memindahkan uang, mis. setor kas toko ke bank. Tidak memengaruhi laba.',
        amount: 'Jumlah transfer',
        from: 'Dari akun',
    },
    opening: {
        title: 'Saldo awal kas',
        desc: 'Isi saldo uang yang sudah ada sebelum memakai aplikasi (dicatat sebagai modal/ekuitas awal).',
        amount: 'Saldo awal',
        from: 'Akun kas/bank',
    },
};

/** Formulir voucher kas (biaya / pendapatan lain / transfer / saldo awal). */
export type VoucherInitial = { amount?: string; date?: string; description?: string; reference?: string; proof?: ProofRow };

export function VoucherSheet({
    type,
    onClose,
    options,
    initial,
}: {
    type: string | null;
    onClose: () => void;
    options: VoucherOptions;
    initial?: VoucherInitial;
}) {
    const idem = useIdempotency();
    const form = useForm({
        type: type ?? 'expense',
        date: new Date().toISOString().slice(0, 10),
        cash_account_id: options.cash_accounts[0]?.value ?? '',
        to_cash_account_id: '',
        expense_category_id: '',
        account_id: '',
        supplier_id: '',
        amount: '',
        description: '',
        reference: '',
        attachments: [] as File[],
        proof_ids: [] as number[],
        project_id: '',
        department_id: '',
        tags: [] as string[],
    });
    useEffect(() => {
        if (type) {
            form.reset();
            form.clearErrors();
            form.setData((d) => ({
                ...d,
                type,
                description: initial?.description ?? (type === 'opening' ? 'Saldo awal kas' : ''),
                amount: initial?.amount ?? '',
                date: initial?.date ?? d.date,
                reference: initial?.reference ?? '',
                proof_ids: initial?.proof ? [initial.proof.id] : [],
            }));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [type]);
    // isi formulir dari bukti yang sudah terverifikasi (hanya kolom yang masih kosong)
    const useProof = useCallback(
        (p: ProofRow) =>
            form.setData((d) => ({
                ...d,
                amount: d.amount || (p.total ? String(Math.round(Number(p.total))) : ''),
                date: p.doc_date ?? d.date,
                reference: d.reference || p.reference || '',
                description: d.description || [p.doc_type_label, p.merchant].filter(Boolean).join(' — '),
            })),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [],
    );
    const d = form.data;
    const c = copy[d.type] ?? copy.expense;
    return (
        <Sheet open={!!type} onOpenChange={(v) => !v && onClose()}>
            <SheetContent className="w-full overflow-y-auto sm:max-w-md">
                <SheetHeader className="border-b">
                    <SheetTitle>{c.title}</SheetTitle>
                    <SheetDescription>{c.desc}</SheetDescription>
                </SheetHeader>
                <div className="grid grid-cols-1 gap-4 p-4">
                    {d.type === 'expense' && (
                        <Field label="Kategori biaya" required error={form.errors.expense_category_id}>
                            <SelectInput
                                value={d.expense_category_id}
                                onChange={(v) => form.setData('expense_category_id', v)}
                                options={options.categories}
                                placeholder="Pilih kategori"
                            />
                        </Field>
                    )}
                    {d.type === 'income' && (
                        <Field label="Jenis pendapatan" help="Kosongkan untuk Pendapatan Lain-lain">
                            <SelectInput
                                value={d.account_id}
                                onChange={(v) => form.setData('account_id', v)}
                                options={options.income_accounts}
                                allowEmpty
                                emptyLabel="Pendapatan Lain-lain"
                            />
                        </Field>
                    )}
                    <Field label={c.amount} required error={form.errors.amount}>
                        <MoneyInput value={d.amount} onChange={(v) => form.setData('amount', v)} />
                    </Field>
                    <Field label={c.from} required error={form.errors.cash_account_id}>
                        <SelectInput value={d.cash_account_id} onChange={(v) => form.setData('cash_account_id', v)} options={options.cash_accounts} />
                    </Field>
                    {d.type === 'transfer' && (
                        <Field label="Ke akun" required error={form.errors.to_cash_account_id}>
                            <SelectInput
                                value={d.to_cash_account_id}
                                onChange={(v) => form.setData('to_cash_account_id', v)}
                                options={options.cash_accounts.filter((o) => o.value !== d.cash_account_id)}
                                placeholder="Pilih akun tujuan"
                            />
                        </Field>
                    )}
                    <Field label="Tanggal" required error={form.errors.date}>
                        <Input type="date" className="h-9" value={d.date} onChange={(e) => form.setData('date', e.target.value)} />
                    </Field>
                    <Field label="Keterangan" required error={form.errors.description}>
                        <Textarea
                            value={d.description}
                            onChange={(e) => form.setData('description', e.target.value)}
                            placeholder={d.type === 'expense' ? 'Contoh: Token listrik November' : ''}
                        />
                    </Field>
                    {options.tagging && (d.type === 'expense' || d.type === 'income') && (
                        <TaggingFields
                            options={options.tagging}
                            value={{ project_id: d.project_id, department_id: d.department_id, tags: d.tags }}
                            onChange={(v) => form.setData((x) => ({ ...x, ...v }))}
                            errors={form.errors as Record<string, string>}
                        />
                    )}
                    <Field label="No. referensi / bukti">
                        <Input className="h-9" value={d.reference} onChange={(e) => form.setData('reference', e.target.value)} />
                    </Field>
                    {d.type !== 'opening' && (
                        <ProofPicker
                            key={type ?? 'none'}
                            value={d.proof_ids}
                            onChange={(ids) => form.setData('proof_ids', ids)}
                            required={!d.attachments.length}
                            error={form.errors.proof_ids ?? form.errors['proof_ids.0' as keyof typeof form.errors]}
                            onUse={useProof}
                            initial={initial?.proof ? [initial.proof] : []}
                            label="Bukti (foto nota / struk / bukti transfer)"
                        />
                    )}
                    {d.type === 'expense' && (
                        <label className="hover:bg-muted/50 flex cursor-pointer items-center gap-2 rounded-md border border-dashed px-3 py-2 text-sm">
                            <Paperclip className="text-muted-foreground size-4" />
                            {d.attachments.length ? `${d.attachments.length} PDF dipilih` : 'Atau lampirkan PDF (faktur/kuitansi digital)'}
                            <input
                                type="file"
                                multiple
                                accept="application/pdf"
                                className="hidden"
                                onChange={(e) => form.setData('attachments', Array.from(e.target.files ?? []).slice(0, 5))}
                            />
                        </label>
                    )}
                    {form.errors['attachments.0' as keyof typeof form.errors] && (
                        <p className="text-destructive text-xs">{form.errors['attachments.0' as keyof typeof form.errors]}</p>
                    )}
                </div>
                <div className="bg-background sticky bottom-0 flex justify-end gap-2 border-t p-4">
                    <Button variant="outline" onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        disabled={form.processing}
                        onClick={() =>
                            form.post('/finance/vouchers', {
                                forceFormData: true,
                                headers: idem.headers(),
                                onSuccess: () => {
                                    idem.renew();
                                    onClose();
                                },
                            })
                        }
                    >
                        {form.processing && <LoaderCircle className="animate-spin" />} Simpan
                    </Button>
                </div>
            </SheetContent>
        </Sheet>
    );
}
