<?php

namespace App\Domain\Support;

use App\Models\Department;
use App\Models\Project;

/**
 * Dokumen yang bisa ditandai proyek, departemen, dan tag bebas.
 * Penanda ikut tersalin ke jurnal (lihat JournalService) sehingga laba per proyek/departemen dihitung dari buku besar.
 */
trait HasProjectTags
{
    public function initializeHasProjectTags(): void
    {
        $this->mergeCasts(['tags' => 'array']);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    /** Ringkasan untuk ditampilkan di halaman detail. */
    public function taggingSummary(): array
    {
        return [
            'project' => $this->project_id ? $this->project?->only(['id', 'code', 'name']) : null,
            'department' => $this->department_id ? $this->department?->only(['id', 'code', 'name']) : null,
            'tags' => array_values($this->tags ?? []),
        ];
    }
}
