import { Field, SelectInput } from '@/components/app/page';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { type Option } from '@/types';
import { Link } from '@inertiajs/react';
import { Building2, FolderKanban, Tag as TagIcon, X } from 'lucide-react';
import { useId, useState } from 'react';

export interface TaggingOptions {
    projects: Option[];
    departments: Option[];
    tags: string[];
}

export interface TaggingValue {
    project_id: string;
    department_id: string;
    tags: string[];
}

export const emptyTagging: TaggingValue = { project_id: '', department_id: '', tags: [] };

export function taggingFrom(
    src?: { project_id?: number | string | null; department_id?: number | string | null; tags?: string[] | null } | null,
): TaggingValue {
    return {
        project_id: src?.project_id ? String(src.project_id) : '',
        department_id: src?.department_id ? String(src.department_id) : '',
        tags: Array.isArray(src?.tags) ? src.tags : [],
    };
}

/** Input proyek, departemen & tag. Tag baru diketik lalu Enter/koma; saran diambil dari tag yang pernah dipakai. */
export function TaggingFields({
    options,
    value,
    onChange,
    errors = {},
    compact,
}: {
    options: TaggingOptions;
    value: TaggingValue;
    onChange: (v: TaggingValue) => void;
    errors?: Partial<Record<string, string>>;
    compact?: boolean;
}) {
    const [draft, setDraft] = useState('');
    const listId = useId();
    const addTag = (raw: string) => {
        const t = raw.trim().replace(/\s+/g, ' ');
        if (!t || value.tags.some((x) => x.toLowerCase() === t.toLowerCase()) || value.tags.length >= 10) return setDraft('');
        onChange({ ...value, tags: [...value.tags, t.slice(0, 60)] });
        setDraft('');
    };
    const tagError = errors.tags ?? Object.entries(errors).find(([k]) => k.startsWith('tags.'))?.[1];

    return (
        <div className={compact ? 'grid gap-3 sm:grid-cols-3' : 'grid gap-3'}>
            <Field label="Proyek" error={errors.project_id} help={compact ? undefined : 'Untuk laporan laba per proyek'}>
                <SelectInput
                    value={value.project_id}
                    onChange={(v) => onChange({ ...value, project_id: v })}
                    options={options.projects}
                    allowEmpty
                    emptyLabel="— Tanpa proyek —"
                    placeholder={options.projects.length ? 'Pilih proyek' : 'Belum ada proyek'}
                />
            </Field>
            <Field label="Departemen" error={errors.department_id}>
                <SelectInput
                    value={value.department_id}
                    onChange={(v) => onChange({ ...value, department_id: v })}
                    options={options.departments}
                    allowEmpty
                    emptyLabel="— Tanpa departemen —"
                    placeholder={options.departments.length ? 'Pilih departemen' : 'Belum ada departemen'}
                />
            </Field>
            <Field label="Tag" error={tagError} help={compact ? undefined : 'Ketik lalu tekan Enter'}>
                <div className="border-input flex min-h-9 flex-wrap items-center gap-1 rounded-md border px-2 py-1">
                    {value.tags.map((t) => (
                        <Badge key={t} variant="secondary" className="gap-1">
                            {t}
                            <button
                                type="button"
                                aria-label={`Hapus tag ${t}`}
                                onClick={() => onChange({ ...value, tags: value.tags.filter((x) => x !== t) })}
                            >
                                <X className="size-3" />
                            </button>
                        </Badge>
                    ))}
                    <Input
                        list={listId}
                        value={draft}
                        onChange={(e) => (e.target.value.endsWith(',') ? addTag(e.target.value.slice(0, -1)) : setDraft(e.target.value))}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                addTag(draft);
                            } else if (e.key === 'Backspace' && !draft && value.tags.length) {
                                onChange({ ...value, tags: value.tags.slice(0, -1) });
                            }
                        }}
                        onBlur={() => draft && addTag(draft)}
                        placeholder={value.tags.length ? '' : 'Contoh: Ramadan'}
                        className="h-7 min-w-24 flex-1 border-0 px-1 shadow-none focus-visible:ring-0"
                    />
                    <datalist id={listId}>
                        {options.tags
                            .filter((t) => !value.tags.includes(t))
                            .map((t) => (
                                <option key={t} value={t} />
                            ))}
                    </datalist>
                </div>
            </Field>
        </div>
    );
}

/** Tampilan ringkas penanda di halaman detail dokumen. */
export function TaggingBadges({
    project,
    department,
    tags,
}: {
    project?: { id: number; code: string; name: string } | null;
    department?: { id: number; name: string } | null;
    tags?: string[] | null;
}) {
    if (!project && !department && !tags?.length) return null;
    return (
        <div className="flex flex-wrap items-center gap-1.5 text-xs">
            {project && (
                <Link href={`/reports/project-profit`} className="inline-flex">
                    <Badge variant="outline" className="gap-1">
                        <FolderKanban className="size-3" /> {project.code} · {project.name}
                    </Badge>
                </Link>
            )}
            {department && (
                <Badge variant="outline" className="gap-1">
                    <Building2 className="size-3" /> {department.name}
                </Badge>
            )}
            {tags?.map((t) => (
                <Badge key={t} variant="secondary" className="gap-1">
                    <TagIcon className="size-3" /> {t}
                </Badge>
            ))}
        </div>
    );
}

export interface TaggedDoc {
    project?: { id: number; code: string; name: string } | null;
    department?: { id: number; name: string } | null;
    tags?: string[] | null;
    project_id?: number | null;
    department_id?: number | null;
}
