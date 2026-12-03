<?php

namespace App\Domain\Proofs;

use App\Domain\Audit\AuditLogger;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Jobs\DetectProof;
use App\Models\AdjustmentNote;
use App\Models\CashVoucher;
use App\Models\DownPayment;
use App\Models\Giro;
use App\Models\GoodsReceipt;
use App\Models\PaymentBatch;
use App\Models\SalePayment;
use App\Models\StockDocument;
use App\Models\SupplierPayment;
use App\Models\TransactionProof;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Bukti transaksi: upload (semua format gambar), deteksi otomatis, pemeriksaan, konfirmasi, dan penautan ke transaksi.
 *
 * Prinsip ketelitian: hasil baca otomatis tidak pernah dianggap benar begitu saja.
 * Setiap hasil melewati pemeriksaan (hitungan, tanggal, duplikat, baca ganda, keyakinan);
 * yang tidak lolos sempurna berstatus "Perlu dicek" dan wajib dikonfirmasi manusia sebelum bisa dipakai sebagai bukti.
 */
class ProofService
{
    /** Status yang sah dipakai sebagai bukti transaksi. */
    public const USABLE = ['detected', 'confirmed'];

    public function __construct(private ImageNormalizer $images, private ProofReader $reader) {}

    // ───────────────────────────── Upload ─────────────────────────────

    /**
     * @param  UploadedFile  $original  file asli dari pengguna (disimpan utuh sebagai arsip)
     * @param  UploadedFile|null  $converted  JPEG hasil konversi browser (untuk HEIC/TIFF), opsional
     */
    public function upload(UploadedFile $original, ?UploadedFile $converted = null, ?string $hintDate = null): TransactionProof
    {
        $bid = CurrentBusiness::id();
        $ext = strtolower($original->getClientOriginalExtension() ?: $original->extension() ?: 'bin');
        $mime = (string) $original->getMimeType();
        $source = $converted ?? $original;
        try {
            $norm = $this->images->normalize($source->getRealPath(), (string) $source->getMimeType(), config('proofs.max_edge'));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $original->getClientOriginalName().': '.$e->getMessage()]);
        }

        $sha = hash_file('sha256', $original->getRealPath());
        $dir = "proofs/{$bid}/".now()->format('Y/m');
        $name = (string) Str::uuid();
        $originalPath = $original->storeAs($dir, "{$name}.{$ext}", 'local');
        Storage::disk('local')->put("{$dir}/{$name}.jpg", $norm['jpeg']);

        $proof = TransactionProof::create([
            'number' => NumberSequence::next('transaction_proof'),
            'original_name' => mb_substr($original->getClientOriginalName(), 0, 191), 'original_path' => $originalPath,
            'original_mime' => mb_substr($mime, 0, 100), 'original_size' => $original->getSize(),
            'image_path' => "{$dir}/{$name}.jpg", 'width' => $norm['width'], 'height' => $norm['height'],
            'sha256' => $sha, 'dhash' => $norm['dhash'],
            'status' => $this->reader->available() ? 'pending' : 'manual',
            'proof_date' => $hintDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $hintDate) ? $hintDate : now()->toDateString(),
            'uploaded_by' => auth()->id(),
        ]);
        $proof->update(['issues' => $this->duplicateIssues($proof)]);
        AuditLogger::log('created', $proof, "Bukti {$proof->number} diunggah ({$proof->original_name})");

        if ($proof->status === 'pending') {
            DetectProof::dispatch($proof->id, $bid);
        }

        return $proof;
    }

    // ───────────────────────────── Deteksi ─────────────────────────────

    public function detect(TransactionProof $proof): TransactionProof
    {
        if ($proof->isFinal() || $proof->proofable_id) {
            return $proof; // hasil yang sudah dikonfirmasi/ditautkan tidak ditimpa
        }
        if (! $this->reader->available()) {
            $proof->update(['status' => 'manual', 'error' => null]);

            return $proof;
        }
        $proof->update(['status' => 'processing', 'error' => null]);
        $jpeg = Storage::disk('local')->get($proof->image_path);
        $context = ['business' => (string) CurrentBusiness::get()?->name, 'today' => now()->toDateString()];

        try {
            $first = $this->reader->read($jpeg, $context, 1);
            $second = config('proofs.double_read') ? $this->reader->read($jpeg, $context, 2) : null;
        } catch (ProofReaderException $e) {
            $proof->update(['status' => $e->retryable ? 'pending' : 'failed', 'error' => $e->getMessage()]);
            if ($e->retryable) {
                throw $e; // job akan dicoba ulang
            }

            return $proof;
        } catch (Throwable $e) {
            report($e);
            $proof->update(['status' => 'failed', 'error' => 'Gagal membaca gambar: '.mb_substr($e->getMessage(), 0, 300)]);

            return $proof;
        }

        [$data, $disagree] = $this->reconcile($first, $second);
        $fields = $this->toFields($data);
        $proof->fill($fields + [
            'raw' => ['reads' => array_values(array_filter([$first, $second]))],
            'model' => $first['model'] ?? config('proofs.model'),
            'confidence' => (int) ($data['confidence']['overall'] ?? 0),
            'detected_at' => now(),
            'proof_date' => $fields['doc_date'] ?? $proof->proof_date,
        ]);
        $issues = array_merge($this->checks($proof, $data), $disagree, $this->duplicateIssues($proof));
        $proof->issues = $issues;
        $proof->status = collect($issues)->contains(fn ($i) => $i['level'] !== 'info') ? 'needs_review' : 'detected';
        $proof->save();
        AuditLogger::log('updated', $proof, "Bukti {$proof->number} terbaca otomatis: ".(TransactionProof::TYPES[$proof->doc_type] ?? '-')
            .($proof->total !== null ? ' Rp'.number_format((float) $proof->total, 0, ',', '.') : '').($issues ? ' — perlu dicek' : ''));

        return $proof;
    }

    /** Gabungkan dua pembacaan independen; angka kunci yang berbeda dicatat sebagai masalah. */
    private function reconcile(array $a, ?array $b): array
    {
        if (! $b) {
            return [$a, []];
        }
        $issues = [];
        $labels = ['total' => 'total', 'doc_date' => 'tanggal', 'reference' => 'nomor dokumen', 'doc_type' => 'jenis dokumen', 'subtotal' => 'subtotal', 'tax' => 'pajak'];
        foreach ($labels as $k => $label) {
            $x = $a[$k] ?? null;
            $y = $b[$k] ?? null;
            // subtotal & pajak: hanya bertentangan bila keduanya terbaca (satu kosong = tidak tertulis, bukan beda)
            if (in_array($k, ['subtotal', 'tax'], true) && (! is_numeric($x) || ! is_numeric($y) || (float) $x < 0 || (float) $y < 0)) {
                continue;
            }
            $same = is_numeric($x) && is_numeric($y) ? abs((float) $x - (float) $y) < 0.5 : mb_strtolower(trim((string) $x)) === mb_strtolower(trim((string) $y));
            if (! $same) {
                $issues[] = ['code' => 'reads_disagree', 'level' => 'error', 'field' => $k,
                    'message' => "Dua kali pembacaan memberi {$label} berbeda: ".$this->show($x).' vs '.$this->show($y).'. Cocokkan dengan gambar.'];
            }
        }
        // ambil pembacaan dengan keyakinan total tertinggi sebagai nilai awal
        $pick = (($b['confidence']['total'] ?? 0) > ($a['confidence']['total'] ?? 0)) ? $b : $a;

        return [$pick, $issues];
    }

    private function show(mixed $v): string
    {
        return is_numeric($v) ? ((float) $v < 0 ? 'tidak terbaca' : 'Rp'.number_format((float) $v, 0, ',', '.')) : ($v === '' || $v === null ? 'kosong' : (string) $v);
    }

    /** Ubah hasil AI (−1 / "" = tidak ada) menjadi kolom tabel. */
    private function toFields(array $d): array
    {
        $num = fn ($v) => is_numeric($v) && (float) $v >= 0 ? Dec::round((string) $v, 2) : null;
        $str = fn ($v, $max = 191) => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $max) : null;
        $date = $str($d['doc_date'] ?? '', 10);
        if ($date && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
            $date = null;
        }
        $time = $str($d['doc_time'] ?? '', 8);

        return [
            'doc_type' => array_key_exists($d['doc_type'] ?? '', TransactionProof::TYPES) ? $d['doc_type'] : 'lainnya',
            'merchant' => $str($d['merchant'] ?? ''),
            'doc_date' => $date,
            'doc_time' => $time && preg_match('/^\d{1,2}:\d{2}/', $time) ? substr($time, 0, 5) : null,
            'reference' => $str($d['reference'] ?? '', 100),
            'subtotal' => $num($d['subtotal'] ?? -1), 'discount' => $num($d['discount'] ?? -1), 'tax' => $num($d['tax'] ?? -1), 'total' => $num($d['total'] ?? -1),
            'payment_method' => $str($d['payment_method'] ?? '', 40),
            'direction' => in_array($d['direction'] ?? '', ['in', 'out'], true) ? $d['direction'] : null,
            'items' => collect($d['items'] ?? [])->take(100)->map(fn ($i) => [
                'name' => mb_substr((string) ($i['name'] ?? ''), 0, 191), 'qty' => $num($i['qty'] ?? -1), 'unit_price' => $num($i['unit_price'] ?? -1), 'amount' => $num($i['amount'] ?? -1),
            ])->values()->all(),
        ];
    }

    /** Pemeriksaan konsistensi hasil baca. */
    public function checks(TransactionProof $p, array $d = []): array
    {
        $issues = [];
        $add = function (string $code, string $level, string $message, ?string $field = null) use (&$issues) {
            $issues[] = compact('code', 'level', 'message', 'field');
        };
        $tol = (float) config('proofs.tolerance');
        $min = (int) config('proofs.min_confidence');

        if (($d['is_transaction_document'] ?? true) === false || $p->doc_type === 'bukan_bukti') {
            $add('not_document', 'error', 'Gambar tidak terlihat seperti bukti transaksi.');
        }
        if ($p->total === null || (float) $p->total <= 0) {
            $add('no_total', 'error', 'Nominal total tidak terbaca.', 'total');
        }
        if (! $p->doc_date) {
            $add('no_date', 'warning', 'Tanggal dokumen tidak terbaca; rekap harian memakai tanggal upload.', 'doc_date');
        } elseif (Carbon::parse($p->doc_date)->isAfter(now()->addDay())) {
            $add('future_date', 'error', 'Tanggal dokumen ada di masa depan — kemungkinan salah baca.', 'doc_date');
        } elseif (Carbon::parse($p->doc_date)->isBefore(now()->subYear())) {
            $add('old_date', 'warning', 'Tanggal dokumen lebih dari 1 tahun lalu.', 'doc_date');
        }
        if ($p->subtotal !== null && $p->total !== null) {
            $afterDiscount = (float) $p->subtotal - (float) ($p->discount ?? 0);
            $calc = $afterDiscount + (float) ($p->tax ?? 0);
            // cocok bila pajak ditambahkan (faktur) ATAU sudah termasuk harga (struk retail), atau tanpa diskon/pajak tercetak
            if (abs($calc - (float) $p->total) > $tol && abs($afterDiscount - (float) $p->total) > $tol && abs((float) $p->subtotal - (float) $p->total) > $tol) {
                $add('sum_mismatch', 'warning', 'Subtotal − diskon + pajak ('.$this->show($calc).') tidak sama dengan total ('.$this->show($p->total).'). Bisa ada biaya layanan/pembulatan, atau salah baca.', 'total');
            }
        }
        $items = collect($p->items ?? []);
        if ($items->isNotEmpty() && $items->every(fn ($i) => $i['amount'] !== null)) {
            $sum = $items->sum(fn ($i) => (float) $i['amount']);
            $base = $p->subtotal ?? $p->total;
            if ($base !== null && abs($sum - (float) $base) > $tol && abs($sum - (float) $p->total) > $tol) {
                $add('items_mismatch', 'warning', 'Jumlah rincian barang ('.$this->show($sum).') tidak sama dengan '.($p->subtotal !== null ? 'subtotal' : 'total').' ('.$this->show($base).').', 'items');
            }
            $bad = $items->filter(fn ($i) => $i['qty'] !== null && $i['unit_price'] !== null && abs((float) $i['qty'] * (float) $i['unit_price'] - (float) $i['amount']) > $tol)->count();
            if ($bad > 0) {
                $add('line_mismatch', 'warning', "{$bad} baris barang: qty × harga ≠ jumlah baris (cek diskon per baris atau salah baca).", 'items');
            }
        }
        $conf = $d['confidence'] ?? [];
        foreach (['overall' => 'keseluruhan', 'total' => 'total', 'date' => 'tanggal'] as $k => $label) {
            if (isset($conf[$k]) && (int) $conf[$k] < $min) {
                $add('low_confidence', 'warning', "Keyakinan baca {$label} {$conf[$k]}% (di bawah {$min}%).", $k === 'date' ? 'doc_date' : ($k === 'total' ? 'total' : null));
            }
        }
        if (($d['legibility'] ?? 'jelas') !== 'jelas') {
            $add('legibility', 'warning', 'Gambar '.($d['legibility'] === 'buruk' ? 'sulit dibaca' : 'hanya sebagian terbaca').'. Bila perlu foto ulang lebih dekat & terang.');
        }
        if (! empty($d['currency']) && ! in_array(mb_strtoupper(trim($d['currency'])), ['IDR', 'RP', 'RUPIAH'], true)) {
            $add('currency', 'warning', "Mata uang tertulis {$d['currency']}, bukan Rupiah.");
        }
        if (! empty($d['notes'])) {
            $add('reader_note', 'info', 'Catatan pembaca: '.mb_substr((string) $d['notes'], 0, 300));
        }

        return $issues;
    }

    /** Deteksi duplikat: file sama, foto ulang nota yang sama, atau dokumen dengan nomor+tanggal+nominal sama. */
    public function duplicateIssues(TransactionProof $p): array
    {
        $issues = [];
        $others = TransactionProof::where('id', '!=', $p->id)->where('status', '!=', 'rejected');
        if ($dup = (clone $others)->where('sha256', $p->sha256)->first()) {
            $issues[] = ['code' => 'duplicate_file', 'level' => 'error', 'field' => null, 'message' => "File yang sama sudah diunggah sebagai {$dup->number}."];
        } elseif ($p->dhash) {
            $similar = (clone $others)->whereNotNull('dhash')->where('created_at', '>=', now()->subDays(120))->get(['id', 'number', 'dhash'])
                ->first(fn ($o) => ImageNormalizer::hamming($o->dhash, $p->dhash) <= 4);
            if ($similar) {
                $issues[] = ['code' => 'similar_image', 'level' => 'warning', 'field' => null, 'message' => "Gambar sangat mirip dengan {$similar->number} — kemungkinan nota yang sama difoto ulang."];
            }
        }
        if ($p->total !== null && $p->doc_date && $p->reference) {
            $same = (clone $others)->where('total', $p->total)->whereDate('doc_date', $p->doc_date)->where('reference', $p->reference)->first();
            if ($same) {
                $issues[] = ['code' => 'duplicate_document', 'level' => 'error', 'field' => 'reference', 'message' => "Nomor, tanggal, dan nominal sama dengan {$same->number} — bukti ganda?"];
            }
        }

        return $issues;
    }

    // ───────────────────────────── Konfirmasi ─────────────────────────────

    /** Konfirmasi manusia: nilai final dicocokkan dengan gambar. Duplikat dokumen tetap ditolak. */
    public function confirm(TransactionProof $proof, array $data): TransactionProof
    {
        $before = $proof->only(['doc_type', 'merchant', 'doc_date', 'reference', 'total']);
        $proof->fill([
            'doc_type' => $data['doc_type'], 'merchant' => $data['merchant'] ?? null, 'doc_date' => $data['doc_date'],
            'doc_time' => $data['doc_time'] ?? $proof->doc_time, 'reference' => $data['reference'] ?? null,
            'subtotal' => $data['subtotal'] ?? $proof->subtotal, 'discount' => $data['discount'] ?? $proof->discount, 'tax' => $data['tax'] ?? $proof->tax,
            'total' => $data['total'], 'direction' => $data['direction'] ?? $proof->direction, 'payment_method' => $data['payment_method'] ?? $proof->payment_method,
            'notes' => $data['notes'] ?? $proof->notes, 'proof_date' => $data['doc_date'],
        ]);
        $dups = array_filter($this->duplicateIssues($proof), fn ($i) => $i['code'] === 'duplicate_document' || $i['code'] === 'duplicate_file');
        if ($dups && empty($data['allow_duplicate'])) {
            throw ValidationException::withMessages(['reference' => array_values($dups)[0]['message'].' Centang "Bukan duplikat" bila memang dokumen berbeda.']);
        }
        $proof->forceFill(['status' => 'confirmed', 'confirmed_by' => auth()->id(), 'confirmed_at' => now(),
            'issues' => array_values(array_filter($proof->issues ?? [], fn ($i) => in_array($i['code'], ['amount_mismatch'], true)))])->save();
        AuditLogger::log('updated', $proof, "Bukti {$proof->number} diverifikasi", $before, $proof->only(['doc_type', 'merchant', 'doc_date', 'reference', 'total']));

        return $proof;
    }

    public function reject(TransactionProof $proof, string $reason): void
    {
        if ($proof->proofable_id) {
            throw ValidationException::withMessages(['proof' => 'Lepaskan dulu dari transaksinya.']);
        }
        $proof->update(['status' => 'rejected', 'notes' => mb_substr($reason, 0, 191)]);
        AuditLogger::log('updated', $proof, "Bukti {$proof->number} ditolak", null, null, $reason);
    }

    // ───────────────────────────── Penautan ─────────────────────────────

    /**
     * Tautkan bukti ke transaksi. Hanya bukti yang lolos pemeriksaan / sudah diverifikasi yang boleh dipakai.
     * Mengembalikan peringatan (mis. nominal berbeda) tanpa menggagalkan.
     */
    public function link(TransactionProof $proof, Model $model): array
    {
        if ($proof->proofable_id && ! ($proof->proofable_type === $model->getMorphClass() && $proof->proofable_id === $model->getKey())) {
            throw ValidationException::withMessages(['proof_ids' => "Bukti {$proof->number} sudah dipakai untuk transaksi lain."]);
        }
        if (! in_array($proof->status, self::USABLE, true)) {
            throw ValidationException::withMessages(['proof_ids' => "Bukti {$proof->number} belum diverifikasi (".(TransactionProof::STATUSES[$proof->status] ?? $proof->status).'). Periksa & konfirmasi datanya dulu.']);
        }
        $warnings = [];
        $issues = array_values(array_filter($proof->issues ?? [], fn ($i) => $i['code'] !== 'amount_mismatch'));
        $amount = self::amountOf($model);
        if ($amount !== null && $proof->total !== null && abs((float) $amount - (float) $proof->total) > (float) config('proofs.tolerance')) {
            $msg = "Nominal bukti {$proof->number} (Rp".number_format((float) $proof->total, 0, ',', '.').') berbeda dengan transaksi (Rp'.number_format((float) $amount, 0, ',', '.').').';
            $issues[] = ['code' => 'amount_mismatch', 'level' => 'warning', 'field' => 'total', 'message' => $msg];
            $warnings[] = $msg;
        }
        $proof->forceFill(['proofable_type' => $model->getMorphClass(), 'proofable_id' => $model->getKey(), 'linked_at' => now(), 'issues' => $issues])->save();
        AuditLogger::log('updated', $proof, "Bukti {$proof->number} ditautkan ke ".self::describe($model));

        return $warnings;
    }

    public function unlink(TransactionProof $proof): void
    {
        $label = $proof->proofable ? self::describe($proof->proofable) : '-';
        $proof->forceFill(['proofable_type' => null, 'proofable_id' => null, 'linked_at' => null,
            'issues' => array_values(array_filter($proof->issues ?? [], fn ($i) => $i['code'] !== 'amount_mismatch'))])->save();
        AuditLogger::log('updated', $proof, "Bukti {$proof->number} dilepas dari {$label}");
    }

    /**
     * Dipanggil saat transaksi dibuat: tautkan bukti yang dipilih; tolak bila bukti wajib tapi tidak ada.
     *
     * @param  array<int|string>  $ids
     * @return list<string> peringatan
     */
    public function attach(Model $model, array $ids, string $kind): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        $proofs = TransactionProof::whereIn('id', $ids)->get();
        if ($proofs->count() !== count($ids)) {
            throw ValidationException::withMessages(['proof_ids' => 'Bukti tidak ditemukan.']);
        }
        $warnings = [];
        foreach ($proofs as $p) {
            $warnings = array_merge($warnings, $this->link($p, $model));
        }

        return $warnings;
    }

    /** Validasi sebelum transaksi disimpan: bukti wajib ada & layak pakai. */
    public function requireProofs(string $kind, array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === [] && self::required($kind)) {
            throw ValidationException::withMessages(['proof_ids' => 'Lampirkan bukti transaksi (foto/gambar nota, struk, atau bukti transfer).']);
        }
        foreach (TransactionProof::whereIn('id', $ids)->get() as $p) {
            if ($p->proofable_id) {
                throw ValidationException::withMessages(['proof_ids' => "Bukti {$p->number} sudah dipakai untuk transaksi lain."]);
            }
            if (! in_array($p->status, self::USABLE, true)) {
                throw ValidationException::withMessages(['proof_ids' => "Bukti {$p->number} belum diverifikasi. Buka & konfirmasi datanya dulu."]);
            }
        }
    }

    public static function required(string $kind): bool
    {
        return (bool) CurrentBusiness::get()?->setting('proof_required', true) && in_array($kind, config('proofs.required_for'), true);
    }

    // ───────────────────────────── Pencocokan ─────────────────────────────

    /** Calon transaksi untuk bukti ini: nominal sama, tanggal ±3 hari, belum punya bukti. */
    public function suggestions(TransactionProof $p): Collection
    {
        if ($p->total === null) {
            return collect();
        }
        $date = Carbon::parse($p->doc_date ?? $p->proof_date);
        [$from, $to] = [$date->copy()->subDays(3)->startOfDay(), $date->copy()->addDays(3)->endOfDay()];
        $tol = (float) config('proofs.tolerance');
        $out = collect();
        foreach ($this->candidates($from, $to) as $m) {
            $amount = self::amountOf($m);
            if ($amount === null || abs((float) $amount - (float) $p->total) > $tol) {
                continue;
            }
            $days = abs(Carbon::parse(self::dateOf($m))->startOfDay()->diffInDays($date->copy()->startOfDay()));
            $out->push(self::summary($m) + ['score' => 100 - $days * 10]);
        }

        return $out->sortByDesc('score')->values()->take(8);
    }

    /** Transaksi (jenis yang wajib bukti) pada rentang tanggal. */
    private function candidates(Carbon $from, Carbon $to): Collection
    {
        return collect()
            ->merge(CashVoucher::whereIn('status', ['posted', 'pending'])->where('type', '!=', 'opening')->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get())
            ->merge(GoodsReceipt::with('invoice')->where('status', 'posted')->whereBetween('date', [$from, $to])->get())
            ->merge(SupplierPayment::whereNull('payment_batch_id')->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get())
            ->merge(StockDocument::whereIn('status', ['posted', 'draft'])->whereBetween('date', [$from, $to])->get())
            ->merge(SalePayment::with('sale:id,number')->whereNull('payment_batch_id')->where('kind', 'receivable')->where('is_void', false)->whereBetween('date', [$from, $to])->get())
            ->merge(DownPayment::where('status', '!=', 'void')->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get())
            ->merge(Giro::where('status', '!=', 'void')->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get())
            ->merge(AdjustmentNote::where('status', 'posted')->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get())
            // pembayaran banyak faktur: buktinya satu untuk seluruh dokumen (penerimaan tunai tidak wajib bukti)
            ->merge(PaymentBatch::with('method:id,type')->whereBetween('date', [$from->toDateString(), $to->toDateString()])->get()
                ->reject(fn ($b) => $b->type === 'receivable' && $b->method?->type === 'cash'));
    }

    /** Transaksi pada satu hari yang wajib bukti tetapi belum punya bukti. */
    public function missingOn(string $day): Collection
    {
        $d = Carbon::parse($day);
        $linked = TransactionProof::whereNotNull('proofable_id')->get(['proofable_type', 'proofable_id'])
            ->map(fn ($p) => $p->proofable_type.'#'.$p->proofable_id)->flip();

        return $this->candidates($d->copy()->startOfDay(), $d->copy()->endOfDay())
            ->filter(fn ($m) => self::required(self::kindOf($m)) && ! $linked->has($m->getMorphClass().'#'.$m->getKey()))
            ->map(fn ($m) => self::summary($m))->values();
    }

    // ───────────────────────────── Info transaksi ─────────────────────────────

    public static function kindOf(Model $m): string
    {
        return TransactionProof::PROOFABLE[$m::class]['key'] ?? 'other';
    }

    public static function amountOf(Model $m): ?string
    {
        return match (true) {
            $m instanceof CashVoucher => (string) $m->amount,
            $m instanceof GoodsReceipt => $m->invoice ? (string) $m->invoice->total : null,
            $m instanceof SupplierPayment, $m instanceof SalePayment, $m instanceof DownPayment, $m instanceof Giro, $m instanceof AdjustmentNote => (string) $m->amount,
            $m instanceof StockDocument => Dec::isPositive((string) $m->total) ? (string) $m->total : null,
            $m instanceof PaymentBatch => (string) $m->total,
            default => null,
        };
    }

    public static function dateOf(Model $m): string
    {
        return Carbon::parse($m->date)->toDateString();
    }

    public static function describe(Model $m): string
    {
        return match (true) {
            $m instanceof CashVoucher => (CashVoucher::TYPES[$m->type] ?? 'Voucher')." {$m->number}",
            $m instanceof GoodsReceipt => "Penerimaan barang {$m->number}",
            $m instanceof SupplierPayment => "Pembayaran supplier {$m->number}",
            $m instanceof StockDocument => ($m->direction === 'in' ? 'Barang masuk' : 'Barang keluar')." {$m->number}",
            $m instanceof SalePayment => 'Pelunasan piutang '.($m->sale?->number ?? '#'.$m->id),
            $m instanceof DownPayment => 'Uang muka '.$m->number,
            $m instanceof Giro => ($m->direction === 'in' ? 'Giro masuk ' : 'Giro keluar ').$m->number,
            $m instanceof AdjustmentNote => (AdjustmentNote::TYPES[$m->party_type] ?? 'Nota potong').' '.$m->number,
            $m instanceof PaymentBatch => PaymentBatch::TYPES[$m->type].' '.$m->number,
            default => class_basename($m).' #'.$m->getKey(),
        };
    }

    public static function urlOf(Model $m): ?string
    {
        return match (true) {
            $m instanceof CashVoucher => "/finance/vouchers/{$m->id}",
            $m instanceof GoodsReceipt => $m->invoice ? "/purchases/invoices/{$m->invoice->id}" : null,
            $m instanceof SupplierPayment => "/purchases/invoices/{$m->purchase_invoice_id}",
            $m instanceof StockDocument => "/inventory/{$m->direction}/{$m->id}",
            $m instanceof SalePayment => "/sales/{$m->sale_id}",
            $m instanceof DownPayment => '/finance/down-payments?party_type='.$m->party_type,
            $m instanceof Giro => '/finance/giros?direction='.$m->direction,
            $m instanceof AdjustmentNote => '/finance/notes?party_type='.$m->party_type,
            $m instanceof PaymentBatch => $m->type === 'receivable' ? '/finance/receipts?q='.$m->number : '/finance/payments?q='.$m->number,
            default => null,
        };
    }

    public static function summary(Model $m): array
    {
        return ['type' => $m->getMorphClass(), 'id' => $m->getKey(), 'kind' => self::kindOf($m), 'label' => self::describe($m),
            'date' => self::dateOf($m), 'amount' => self::amountOf($m), 'url' => self::urlOf($m)];
    }
}
