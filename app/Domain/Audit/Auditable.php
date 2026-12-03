<?php

namespace App\Domain\Audit;

/**
 * Mencatat create/update/delete model ke audit_logs beserta nilai sebelum & sesudah.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(function ($model) {
            AuditLogger::log('created', $model, class_basename($model).' dibuat', null, $model->getAttributes());
        });

        static::updated(function ($model) {
            $changes = $model->getChanges();
            unset($changes['updated_at']);
            if ($changes === []) {
                return;
            }
            $old = array_intersect_key($model->getOriginal(), $changes);
            AuditLogger::log('updated', $model, class_basename($model).' diubah', $old, $changes);
        });

        static::deleted(function ($model) {
            AuditLogger::log('deleted', $model, class_basename($model).' dihapus', $model->getOriginal());
        });
    }
}
