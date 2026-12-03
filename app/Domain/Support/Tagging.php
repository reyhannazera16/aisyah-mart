<?php

namespace App\Domain\Support;

use App\Models\Department;
use App\Models\Project;
use App\Models\Tag;
use Illuminate\Validation\Rule;

/** Validasi, normalisasi & pilihan untuk penanda proyek / departemen / tag pada dokumen. */
class Tagging
{
    public static function rules(): array
    {
        $bid = CurrentBusiness::id();

        return [
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('business_id', $bid)],
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('business_id', $bid)],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:60'],
        ];
    }

    /** Ambil penanda dari input tervalidasi; tag baru otomatis didaftarkan supaya muncul di pilihan berikutnya. */
    public static function extract(array $data): array
    {
        $tags = collect($data['tags'] ?? [])->map(fn ($t) => trim(preg_replace('/\s+/', ' ', (string) $t)))->filter()
            ->unique(fn ($t) => mb_strtolower($t))->values()->all();
        foreach ($tags as $t) {
            Tag::firstOrCreate(['name' => $t]);
        }

        return [
            'project_id' => ($data['project_id'] ?? null) ?: null,
            'department_id' => ($data['department_id'] ?? null) ?: null,
            'tags' => $tags ?: null,
        ];
    }

    /** Buang kunci penanda dari array data (untuk service yang menulis kolom eksplisit). */
    public static function strip(array $data): array
    {
        return array_diff_key($data, array_flip(['project_id', 'department_id', 'tags']));
    }

    public static function options(): array
    {
        return [
            'projects' => Project::where('status', 'active')->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn ($p) => ['value' => (string) $p->id, 'label' => "{$p->code} · {$p->name}"])->values(),
            'departments' => Department::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn ($d) => ['value' => (string) $d->id, 'label' => $d->name])->values(),
            'tags' => Tag::orderBy('name')->pluck('name')->values(),
        ];
    }
}
