/** Label jenis mutasi kas (kolom cash_transactions.type). */
export const cashTypes: Record<string, string> = {
    sale: 'Penjualan',
    receivable_payment: 'Pelunasan piutang',
    purchase_payment: 'Bayar supplier',
    expense: 'Biaya',
    other_income: 'Pendapatan lain',
    opening: 'Saldo awal',
    transfer_in: 'Transfer masuk',
    transfer_out: 'Transfer keluar',
    sales_refund: 'Refund pelanggan',
    purchase_refund: 'Refund supplier',
    pos_over: 'Kas lebih',
    pos_short: 'Kas kurang',
    down_payment: 'Uang muka',
    giro_in: 'Giro cair (masuk)',
    giro_out: 'Giro cair (keluar)',
    reversal: 'Pembatalan',
};
