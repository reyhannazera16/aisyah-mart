<?php

namespace App\Http\Controllers\Reports;

use App\Domain\Audit\AuditLogger;
use App\Domain\Reports\DataQuery;
use App\Domain\Reports\ReportExporter;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SavedQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Laporan › Query Data: pembangun query tanpa SQL, simpan/muat query, jalankan & ekspor. */
class QueryController extends Controller
{
    public function __construct(private DataQuery $query, private ReportExporter $exporter) {}

    public function index(Request $request): Response
    {
        Gate::authorize('report.query');

        return Inertia::render('reports/query', [
            'catalog' => DataQuery::catalog($request->user()),
            'ops' => collect(DataQuery::OPS)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'aggregates' => collect(DataQuery::AGGREGATES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'saved' => SavedQuery::with('creator:id,name')->orderBy('name')->get(['id', 'name', 'dataset', 'definition', 'created_by', 'updated_at'])
                ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'dataset' => $s->dataset, 'definition' => $s->definition, 'user' => $s->creator?->name, 'updated_at' => $s->updated_at]),
            'can' => ['export' => $request->user()->can('report.export')],
        ]);
    }

    public function run(Request $request): JsonResponse
    {
        Gate::authorize('report.query');

        return response()->json($this->query->run($this->definition($request), $request->user()));
    }

    public function export(Request $request, string $format): HttpResponse
    {
        Gate::authorize('report.query');
        abort_unless(in_array($format, ['csv', 'xlsx', 'print'], true), 404);
        abort_unless($request->user()->can('report.export'), 403, 'Anda tidak punya izin export laporan.');
        $def = json_decode((string) $request->query('q'), true);
        abort_unless(is_array($def), 422);
        $result = $this->query->run($def, $request->user());
        $title = trim((string) $request->query('title')) ?: 'Query data';
        AuditLogger::log('exported', null, "Export query data ({$format})", null, ['dataset' => $def['dataset'] ?? null, 'rows' => count($result['rows'])]);

        return $this->exporter->export($format, 'query-data', ['title' => mb_substr($title, 0, 100)], $result, [
            'from' => now()->toDateString(), 'to' => now()->toDateString(), 'period' => 'Per '.now()->format('d/m/Y H:i'),
            'business' => Business::find(CurrentBusiness::id())?->name ?? '', 'filters' => '',
            'printed_at' => now()->format('d/m/Y H:i'), 'user' => $request->user()->name,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('report.query');
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'definition' => ['required', 'array']], ['name.required' => 'Beri nama query.']);
        $def = Validator::make($data['definition'], $this->rules())->validate();
        $this->query->run(array_merge($def, ['limit' => 1]), $request->user()); // pastikan query valid & sesuai izin
        $saved = SavedQuery::updateOrCreate(['name' => $data['name']], ['dataset' => $def['dataset'], 'definition' => $def, 'created_by' => $request->user()->id]);

        return back()->with('success', "Query \"{$saved->name}\" disimpan.");
    }

    public function destroy(SavedQuery $savedQuery): RedirectResponse
    {
        Gate::authorize('report.query');
        $savedQuery->delete();

        return back()->with('success', 'Query dihapus.');
    }

    private function definition(Request $request): array
    {
        return $request->validate($this->rules());
    }

    private function rules(): array
    {
        return [
            'dataset' => ['required', 'string', 'max:40'],
            'columns' => ['nullable', 'array', 'max:30'], 'columns.*' => ['string', 'max:40'],
            'filters' => ['nullable', 'array', 'max:20'], 'filters.*.column' => ['required', 'string', 'max:40'],
            'filters.*.op' => ['required', Rule::in(array_keys(DataQuery::OPS))], 'filters.*.value' => ['nullable', 'string', 'max:200'],
            'group' => ['nullable', 'array', 'max:5'], 'group.*' => ['string', 'max:40'],
            'aggregates' => ['nullable', 'array', 'max:10'], 'aggregates.*.column' => ['nullable', 'string', 'max:40'],
            'aggregates.*.fn' => ['required', Rule::in(array_keys(DataQuery::AGGREGATES))],
            'sort' => ['nullable', 'string', 'max:60'], 'dir' => ['nullable', 'in:asc,desc'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.DataQuery::MAX_ROWS],
        ];
    }
}
