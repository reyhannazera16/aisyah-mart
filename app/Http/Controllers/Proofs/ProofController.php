<?php

namespace App\Http\Controllers\Proofs;

use App\Domain\Proofs\ProofReader;
use App\Domain\Proofs\ProofReaderException;
use App\Domain\Proofs\ProofService;
use App\Domain\Support\Tagging;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AdjustmentNote;
use App\Models\CashAccount;
use App\Models\CashVoucher;
use App\Models\DownPayment;
use App\Models\ExpenseCategory;
use App\Models\Giro;
use App\Models\GoodsReceipt;
use App\Models\PaymentBatch;
use App\Models\SalePayment;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\TransactionProof;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bukti transaksi: unggah, rekap harian, detail & verifikasi, penautan ke transaksi.
 */
class ProofController extends Controller
{
    private const KINDS = ['cash_voucher' => CashVoucher::class, 'goods_receipt' => GoodsReceipt::class, 'supplier_payment' => SupplierPayment::class,
        'stock_document' => StockDocument::class, 'receivable_payment' => SalePayment::class, 'down_payment' => DownPayment::class,
        'giro' => Giro::class, 'adjustment_note' => AdjustmentNote::class, 'payment_batch' => PaymentBatch::class];

    public function __construct(private ProofService $service, private ProofReader $reader) {}

    /** Rekap harian: bukti apa saja yang masuk pada tanggal ini + transaksi yang belum punya bukti. */
    public function index(Request $request): Response
    {
        Gate::authorize('proof.view');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date')) ? $request->query('date') : now()->toDateString();
        $proofs = TransactionProof::with(['proofable', 'uploader:id,name'])->whereDate('proof_date', $date)->where('status', '!=', 'rejected')->latest('id')->get();

        $byType = $proofs->groupBy('doc_type')->map(fn ($g, $t) => [
            'type' => $t ?: 'belum', 'label' => TransactionProof::TYPES[$t] ?? 'Belum terbaca', 'count' => $g->count(),
            'total' => (string) $g->sum(fn ($p) => (float) $p->total), 'in' => (string) $g->where('direction', 'in')->sum(fn ($p) => (float) $p->total),
            'out' => (string) $g->where('direction', 'out')->sum(fn ($p) => (float) $p->total),
        ])->sortByDesc('count')->values();

        return Inertia::render('proofs/index', [
            'date' => $date,
            'proofs' => $proofs->map(fn ($p) => $this->row($p))->values(),
            'by_type' => $byType,
            'totals' => [
                'count' => $proofs->count(), 'verified' => $proofs->whereIn('status', ProofService::USABLE)->count(),
                'review' => $proofs->whereIn('status', ['needs_review', 'manual', 'failed'])->count(),
                'processing' => $proofs->whereIn('status', ['pending', 'processing'])->count(),
                'linked' => $proofs->whereNotNull('proofable_id')->count(),
                'in' => (string) $proofs->where('direction', 'in')->sum(fn ($p) => (float) $p->total),
                'out' => (string) $proofs->where('direction', 'out')->sum(fn ($p) => (float) $p->total),
            ],
            'missing' => $this->service->missingOn($date),
            'backlog' => TransactionProof::whereIn('status', ['needs_review', 'manual', 'failed'])->whereDate('proof_date', '!=', $date)
                ->selectRaw('proof_date, COUNT(*) as c')->groupBy('proof_date')->orderByDesc('proof_date')->limit(10)->get()
                ->map(fn ($r) => ['date' => Carbon::parse($r->proof_date)->toDateString(), 'count' => (int) $r->c]),
            'types' => collect(TransactionProof::TYPES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'reader' => $this->reader->available(),
            'required' => ProofService::required('cash_voucher') || ProofService::required('goods_receipt'),
            'voucher_options' => $request->user()->can('finance.expense') ? $this->voucherOptions() : null,
            'can' => ['upload' => $request->user()->can('proof.upload'), 'verify' => $request->user()->can('proof.verify'),
                'voucher' => $request->user()->can('finance.expense')],
        ]);
    }

    /** Unggah satu/lebih gambar. `converted[i]` = JPEG hasil konversi browser untuk `files[i]` (HEIC/TIFF). */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        Gate::authorize('proof.upload');
        $max = config('proofs.max_upload_kb');
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['required', 'file', "max:{$max}", 'extensions:'.implode(',', config('proofs.extensions'))],
            'converted' => ['nullable', 'array'],
            'converted.*' => ['nullable', 'file', "max:{$max}", 'mimetypes:image/jpeg,image/png,image/webp'],
            'date' => ['nullable', 'date'],
        ], [
            'files.required' => 'Pilih gambar bukti.', 'files.*.extensions' => 'Format tidak didukung. Gunakan JPG, PNG, WEBP, HEIC, HEIF, AVIF, GIF, BMP, atau TIFF.',
            'files.*.max' => 'Ukuran gambar maksimal '.round($max / 1024).' MB.',
        ]);
        $converted = $request->file('converted', []);
        $proofs = [];
        foreach ($request->file('files') as $i => $file) {
            $proofs[] = $this->service->upload($file, $converted[$i] ?? null, $request->input('date'));
        }

        if ($this->wantsJson($request)) {
            return response()->json(['proofs' => array_map(fn ($p) => $this->row($p->fresh()), $proofs)], 201);
        }

        return back()->with('success', count($proofs).' bukti diunggah'.($this->reader->available() ? ' dan sedang dibaca otomatis.' : '. Isi datanya secara manual (pembaca otomatis belum diaktifkan).'));
    }

    public function show(TransactionProof $proof): JsonResponse
    {
        Gate::authorize('proof.view');
        $proof->load(['proofable', 'uploader:id,name', 'confirmer:id,name']);

        return response()->json($this->row($proof, true) + [
            'suggestions' => $proof->proofable_id ? [] : $this->service->suggestions($proof),
        ]);
    }

    /** Status ringkas untuk polling dari komponen upload. */
    public function status(Request $request): JsonResponse
    {
        Gate::authorize('proof.view');
        $ids = array_slice(array_filter(array_map('intval', explode(',', (string) $request->query('ids')))), 0, 50);

        return response()->json(TransactionProof::whereIn('id', $ids)->get()->map(fn ($p) => $this->row($p))->values());
    }

    public function image(TransactionProof $proof, string $variant = 'view'): StreamedResponse
    {
        Gate::authorize('proof.view');
        $path = $variant === 'original' ? $proof->original_path : ($proof->image_path ?? $proof->original_path);
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        $name = str_replace(['/', '\\'], '-', $variant === 'original' ? $proof->original_name : "{$proof->number}.jpg");

        return Storage::disk('local')->response($path, $name, [
            'Content-Type' => $variant === 'original' ? $proof->original_mime : 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff',
        ], $variant === 'original' ? 'attachment' : 'inline');
    }

    public function confirm(Request $request, TransactionProof $proof): JsonResponse|RedirectResponse
    {
        Gate::authorize('proof.verify');
        abort_if($proof->status === 'rejected', 422, 'Bukti ini sudah ditolak.');
        $data = $request->validate([
            'doc_type' => ['required', Rule::in(array_keys(TransactionProof::TYPES))],
            'merchant' => ['nullable', 'string', 'max:191'],
            'doc_date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'doc_time' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'reference' => ['nullable', 'string', 'max:100'],
            'subtotal' => ['nullable', 'numeric', 'min:0'], 'discount' => ['nullable', 'numeric', 'min:0'], 'tax' => ['nullable', 'numeric', 'min:0'],
            'total' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'direction' => ['nullable', 'in:in,out'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:191'],
            'allow_duplicate' => ['boolean'],
        ], ['total.gt' => 'Isi nominal total sesuai bukti.', 'doc_date.required' => 'Isi tanggal sesuai bukti.']);
        abort_if($data['doc_type'] === 'bukan_bukti', 422, 'Gunakan "Tolak" untuk gambar yang bukan bukti transaksi.');
        $proof = $this->service->confirm($proof, $data);

        return $this->wantsJson($request)
            ? response()->json($this->row($proof->fresh(['proofable']), true))
            : back()->with('success', "Bukti {$proof->number} terverifikasi.");
    }

    public function reject(Request $request, TransactionProof $proof): JsonResponse|RedirectResponse
    {
        Gate::authorize('proof.verify');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:191']])['reason'];
        $this->service->reject($proof, $reason);

        return $this->wantsJson($request) ? response()->json($this->row($proof->fresh())) : back()->with('success', "Bukti {$proof->number} ditolak.");
    }

    private function voucherOptions(): array
    {
        $opt = fn ($rows, $label = 'name') => $rows->map(fn ($r) => ['value' => (string) $r->id, 'label' => is_callable($label) ? $label($r) : $r->{$label}])->values();

        return [
            'cash_accounts' => $opt(CashAccount::where('is_active', true)->orderBy('name')->get(['id', 'name', 'balance']), fn ($a) => $a->name.' · saldo Rp'.number_format((float) $a->balance, 0, ',', '.')),
            'categories' => $opt(ExpenseCategory::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
            'income_accounts' => $opt(Account::where('is_postable', true)->whereIn('type', ['revenue', 'other_income', 'equity'])->orderBy('code')->get(['id', 'code', 'name']), fn ($a) => "{$a->code} · {$a->name}"),
            'suppliers' => $opt(Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name'])),
            'tagging' => Tagging::options(),
        ];
    }

    private function wantsJson(Request $request): bool
    {
        return $request->expectsJson() && ! $request->header('X-Inertia');
    }

    public function link(Request $request, TransactionProof $proof): RedirectResponse
    {
        Gate::authorize('proof.verify');
        $data = $request->validate(['kind' => ['required', Rule::in(array_keys(self::KINDS))], 'id' => ['required', 'integer']]);
        /** @var Model $model */
        $model = self::KINDS[$data['kind']]::findOrFail($data['id']);
        $warnings = $this->service->link($proof, $model);

        return back()->with($warnings ? 'warning' : 'success', $warnings ? implode(' ', $warnings) : "Bukti {$proof->number} ditautkan ke ".ProofService::describe($model).'.');
    }

    public function unlink(TransactionProof $proof): RedirectResponse
    {
        Gate::authorize('proof.verify');
        $this->service->unlink($proof);

        return back()->with('success', 'Bukti dilepas dari transaksi.');
    }

    /** Baca ulang sekarang (mis. setelah kunci API dipasang atau foto diperbaiki). */
    public function reprocess(Request $request, TransactionProof $proof): JsonResponse|RedirectResponse
    {
        Gate::authorize('proof.upload');
        abort_if($proof->isFinal() || $proof->proofable_id, 422, 'Bukti yang sudah diverifikasi/ditautkan tidak dibaca ulang.');
        abort_unless($this->reader->available(), 422, 'Pembaca otomatis belum diaktifkan. Pasang ANTHROPIC_API_KEY di server, atau isi data secara manual.');
        $proof->update(['status' => 'pending']);
        try {
            $proof = $this->service->detect($proof);
        } catch (ProofReaderException $e) {
            abort_if($this->wantsJson($request), 503, $e->getMessage());

            return back()->with('error', $e->getMessage());
        }

        return $this->wantsJson($request)
            ? response()->json($this->row($proof->fresh()))
            : back()->with('success', "Bukti {$proof->number}: ".(TransactionProof::STATUSES[$proof->status] ?? $proof->status).'.');
    }

    private function row(TransactionProof $p, bool $full = false): array
    {
        $row = [
            'id' => $p->id, 'number' => $p->number, 'status' => $p->status, 'status_label' => TransactionProof::STATUSES[$p->status] ?? $p->status,
            'doc_type' => $p->doc_type, 'doc_type_label' => $p->doc_type ? (TransactionProof::TYPES[$p->doc_type] ?? $p->doc_type) : null,
            'merchant' => $p->merchant, 'doc_date' => $p->doc_date?->toDateString(), 'doc_time' => $p->doc_time, 'reference' => $p->reference,
            'total' => $p->total, 'direction' => $p->direction, 'confidence' => $p->confidence, 'issues' => $p->issues ?? [], 'error' => $p->error,
            'proof_date' => $p->proof_date?->toDateString(), 'original_name' => $p->original_name, 'created_at' => $p->created_at,
            'image_url' => route('proofs.image', $p), 'usable' => in_array($p->status, ProofService::USABLE, true),
            'linked' => $p->proofable ? ProofService::summary($p->proofable) : null,
        ];
        if ($full) {
            $row += [
                'subtotal' => $p->subtotal, 'discount' => $p->discount, 'tax' => $p->tax, 'payment_method' => $p->payment_method, 'items' => $p->items ?? [],
                'notes' => $p->notes, 'width' => $p->width, 'height' => $p->height, 'original_url' => route('proofs.image', [$p, 'original']),
                'uploader' => $p->uploader?->name, 'confirmer' => $p->confirmer?->name, 'confirmed_at' => $p->confirmed_at, 'model' => $p->model,
            ];
        }

        return $row;
    }
}
